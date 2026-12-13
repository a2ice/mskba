import * as T from 'three';
import {createAthlete} from './court-athlete.js';

const V=(...xyz)=>new T.Vector3(...xyz);
const angle=v=>Math.atan2(v.x,v.z);
const wrap=a=>Math.atan2(Math.sin(a),Math.cos(a));
const random=(a,b)=>a+Math.random()*(b-a);
const smooth=(a,b,dt)=>T.MathUtils.lerp(a,b,1-Math.exp(-dt*5));

// Horizontal swept body against the actual seat footprint, including
// the temporary training bench. Starting inside permits an escape, not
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
    let seats=[],footprints=[],temporaryFootprint=null,fallback=null,bounds=null,humanSeat=null,localOpen=false;
    const photos=[];let serial=0,photoJob=null;
    function clear(){
        for(const actor of actors.values()){releaseBall(actor);actor.model.dispose();}
        actors.clear();humanSeat=null;photoJob=null;if(fallback)fallback.visible=false;
    }
    function remove(id){
        const actor=actors.get(id);
        if(!actor)return;
        releaseBall(actor);actor.model.dispose();actors.delete(id);
        if(fallback&&!actors.size&&!localOpen&&!humanSeat)fallback.visible=false;
    }
    function disposeFallback(){
        if(!fallback)return;
        group.remove(fallback);
        fallback.traverse(o=>{if(o.isMesh){o.geometry.dispose();o.material.dispose();}});
        fallback=null;
    }
    function rebuild(cfg,model){
        clear();disposeFallback();seats=[];footprints=[];temporaryFootprint=null;bounds=cfg;
        model.updateMatrixWorld(true);
        model.traverse(o=>{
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
        // Some real courts have no bench amenity. A temporary game-only
        // bench gives the spectators somewhere to sit, without saving a venue change.
        if(seats.length<3){
            fallback=new T.Group();group.add(fallback);fallback.visible=localOpen;
            const center=V(0,0,cfg.W/2-.65);
            const box=(w,h,d,x,y,z,color)=>{
                const m=new T.Mesh(new T.BoxGeometry(w,h,d),new T.MeshStandardMaterial({color,roughness:.8}));
                m.position.set(x,y,z);fallback.add(m);
            };
            box(2.7,.12,.43,center.x,.49,center.z,0x927457);
            temporaryFootprint=new T.Box3(V(center.x-1.35,0,center.z-.215),V(center.x+1.35,.55,center.z+.215));
            for(const x of [-1.12,1.12])box(.13,.43,.33,x,.215,center.z,0x4c5055);
            for(const x of [-.84,0,.84])seats.push({point:V(x,0,center.z),inward:V(0,0,-1),top:.55,temporary:true});
        }
    }
    function send(player,build,style,config){
        if(!seats.length||!player)return false;
        remove(player.id);
        const occupied=new Set([...actors.values()].map(a=>a.seat));if(humanSeat)occupied.add(humanSeat);
        const seat=seats.filter(s=>!occupied.has(s)).sort((a,b)=>a.point.distanceToSquared(player.feet)-b.point.distanceToSquared(player.feet))[0];
        if(!seat)return false;
        const model=createAthlete(group,player.id,['#e98a32','#428eea','#48aa6d','#bc4545'][player.id-1],request);
        model.configure(build,style);model.feet.copy(player.feet);model.orient(V(Math.sin(player.heading),0,Math.cos(player.heading)));
        const actor={id:player.id,config,model,seat,speed:0,velocity:V(),routeTime:0,route:V(),phase:'walk',sit:0,rest:0,phone:0,talk:0,headYaw:0,clock:0,delay:random(1.8,5.8),kind:'watch',target:null,flash:0,phoneYaw:0,phonePitch:0,nudge:0,blocked:0,nudgeTime:0,nudgeCooldown:0,waypoint:null,avoidSide:player.id%2?1:-1};
        actors.set(player.id,actor);if(seat.temporary&&fallback)fallback.visible=true;
        request();return true;
    }
    function collisionBoxes(){return temporaryFootprint&&fallback?.visible?[...footprints,temporaryFootprint]:footprints;}
    function nearSeat(player){
        if(!player||player.carrying||player.locked||player.jumping)return null;
        const occupied=new Set([...actors.values()].map(a=>a.seat));
        return seats.filter(s=>!occupied.has(s)&&s!==humanSeat&&s.point.distanceTo(player.feet)<1.22&&player.feet.clone().sub(s.point).dot(s.inward)>.28)
            .sort((a,b)=>a.point.distanceToSquared(player.feet)-b.point.distanceToSquared(player.feet))[0]??null;
    }
    function reserveSeat(player){
        const seat=nearSeat(player);
        if(!seat)return null;
        humanSeat=seat;if(seat.temporary&&fallback)fallback.visible=true;request();return seat;
    }
    function releaseSeat(){humanSeat=null;request();}
    function setAction(a,kind,time){
        a.kind=kind;a.delay=time;a.clock=0;a.target=null;
        // A gesture belongs to a single conversational turn, not every frame.
        // Most exchanges use just the head and gaze.
        a.gesture=(kind==='talk'||kind==='reply')&&Math.random()<.35;
        a.gestureAt=random(.35,.8);a.gestureDuration=random(.55,1.15);

    }
    function choose(a){
        const n=Math.random();
        const neighbors=[...actors.values()].filter(b=>b!==a&&b.phase==='seated'&&!b.ball&&!b.returnGoal&&b.seat.point.distanceTo(a.seat.point)<1.9);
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
        }else setAction(a,n<.93?'photo':'video',n<.93?random(2.5,4):random(4,9));
    }
    const radius=.76;
    function walk(a,dt,players){
        const {model,seat}=a,feet=model.feet,goal=a.returnGoal??seat.point.clone().addScaledVector(seat.inward,.64);
        const obstacles=[...players.filter(p=>p.visible),...Array.from(actors.values()).filter(b=>b!==a).map(b=>({feet:b.model.feet}))];
        const safe=p=>obstacles.every(o=>p.distanceToSquared(o.feet)>=radius*radius-1e-5||p.distanceToSquared(o.feet)>feet.distanceToSquared(o.feet)+1e-5);
        const inside=p=>!bounds||Math.abs(p.x)<bounds.L/2+.5&&Math.abs(p.z)<bounds.W/2+.5;
        const delta=goal.clone().sub(feet),distance=delta.length();
        if(distance<.045&&safe(goal)){
            feet.copy(goal);a.speed=0;a.velocity.setScalar(0);model.walk(V(),0,dt);
            if(a.returnGoal){
                const finish=a.finishReturn;a.finishReturn=null;
                if(finish?.(feet.clone(),model.heading)===false){a.returnGoal=null;a.phase='walk';a.routeTime=0;}
                else remove(a.id);
            }
            else{a.phase='sit';a.clock=0;}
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
    function releaseBall(a,kick=false){
        if(!a.ball)return;
        const point=a.ball.ball.clone();
        a.ball.releaseBench(point,kick?a.seat.inward.clone().applyAxisAngle(V(0,1,0),random(-.8,.8)).multiplyScalar(random(6,10)).setY(random(2,3.7)):V());
        a.ball=null;a.ballKind=null;if(!kick)a.kick=0;
    }
    function receive(player,point,velocity){
        for(const a of actors.values()){
            if(a.phase!=='seated'||a.ball||a.returnGoal)continue;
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
        a.finishReturn=finish;a.phase=a.sit>.02?'stand':'walk';
        a.rest=a.phone=a.talk=a.kick=a.scroll=a.show=a.headDown=a.gestureWeight=0;a.waypoint=null;a.routeTime=0;a.velocity.setScalar(0);
        return true;
    }
    function update(dt,watch,players=[]){
        if(!actors.size)return false;
        for(const a of actors.values()){
            const {model,seat}=a;
            if(a.phase==='walk'){
                walk(a,dt,players);if(!actors.has(a.id))continue;
            }else if(a.phase==='kick-follow'){
                a.kick=Math.max(0,a.kick-dt/.26);
                if(!a.kick)a.phase='sit';
            }else if(a.phase==='stand'){
                a.sit=Math.max(0,a.sit-dt/.55);
                model.feet.copy(seat.point).addScaledVector(seat.inward,.64*(1-a.sit));
                if(!a.sit)a.phase='walk';
            }else{
                model.walk(V(),0,dt);
                model.orient(seat.inward);
                if(a.phase==='sit'){
                    a.sit=Math.min(1,a.sit+dt/.6);
                    model.feet.copy(seat.point).addScaledVector(seat.inward,.64*(1-a.sit));
                    if(a.sit>=1){a.phase='seated';a.clock=0;}
                }else{
                    a.delay-=dt;a.clock+=dt;
                    if(a.delay<=0&&!a.ball)choose(a);
                    const shutter=a.kind==='photo'&&a.clock>=1.15&&a.clock-dt<1.15;
                    if(shutter)a.flash=.105;
                    a.shutter=shutter;
                    a.flash=Math.max(0,a.flash-dt);
                    const look=a.target&&actors.has(a.target.id)?a.target.model.feet:watch;
                    const yaw=look?T.MathUtils.clamp(wrap(angle(look.clone().sub(model.feet))-angle(seat.inward)),-1.45,1.45):0;
                    const subject=players.find(p=>p.feet===watch);
                    const target=watch?.clone().setY((subject?.height??1.85)*.78+(subject?.lift??0));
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
                    a.rest=smooth(a.rest,a.kind==='rest'?1:0,dt);
                    a.phone=smooth(a.phone,a.kind==='photo'||a.kind==='video'||scrolling||showing?1:0,dt);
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
            let prop=null;
            if(a.ball?.benchHolding===false){a.ball=null;a.ballKind=null;a.kick=0;}
            if(a.ball){
                a.ballClock+=dt;
                const t=a.ballClock,kind=a.ballKind;
                a.rest=a.phone=a.talk=a.scroll=a.show=a.headDown=a.gestureWeight=0;a.flash=0;
                if(kind==='kick'){
                    a.sit=Math.max(0,a.sit-dt/.6);
                    a.kick=T.MathUtils.clamp((t-.75)/.22,0,1);
                    prop=V(-.15,.12,.43);
                }else if(kind==='spin'){
                    prop=V(-.27,1.25,.36);
                }else{
                    const phase=(t/.55)%1;
                    prop=V(-.31,.12+.66*4*phase*(1-phase),.49);
                }
                const world=prop.clone().applyAxisAngle(V(0,1,0),model.heading).add(model.feet);
                a.ball.positionBench(world,kind==='spin'?t*2:t*.4);
                if(kind==='kick'&&t>=.97){releaseBall(a,true);a.phase='kick-follow';a.kick=1;prop=null;}
                else if(t>5){releaseBall(a);a.delay=2;}
            }
            model.tick(dt);
            model.render(dt,false,false,false,0,true,{sit:a.sit,hip:(seat.top+.10)/(model.height/1.85),rest:a.rest,headYaw:a.headYaw,phone:a.phone,phoneYaw:a.phoneYaw,phonePitch:a.phonePitch,scroll:a.scroll??0,showPhone:a.show??0,showSide:a.showSide??1,headDown:a.headDown??0,talk:a.talk,talkGesture:a.gestureWeight??0,talkSide:a.gestureSide??1,flash:a.flash/.105,nudge:a.nudge,photoTarget:a.kind==='photo'||a.kind==='video'?a.photoTarget:null,ballProp:prop,ballKind:a.ballKind,kick:a.kick??0});
            if(a.ball&&a.ballKind==='spin'){const tip=model.spinTip();if(tip)a.ball.positionBench(tip.add(V(0,.12,0)),a.ballClock*2);}
            if(a.shutter){
                a.shutter=false;
                const pose=model.phonePose();
                if(pose&&!photoJob)photoJob={...pose,bot:a.id};
            }
        }
        return true;
    }
    return {rebuild,send,remove,clear,update,receive,returnPlayer,nearSeat,reserveSeat,releaseSeat,collisionBoxes,
        setLocal(value){localOpen=value;if(fallback)fallback.visible=value||actors.size>0;},
        get roster(){return [...actors.values()].map(a=>({id:a.id,config:a.config,returning:!!a.returnGoal,seated:a.phase==='seated',holding:!!a.ball}));},
        get hasBall(){return [...actors.values()].some(a=>!!a.ball);},
        target(id){const a=actors.get(id);return a?.phase==='seated'&&!a.ball?a.model.feet.clone().addScaledVector(a.seat.inward,.4).setY(1.15):null;},
        get photos(){return photos;},
        takePhoto(capture,players){
            if(!photoJob)return false;
            const job=photoJob;photoJob=null;
            if(!capture)return false;
            const restore=players.filter(p=>p.visible).map(p=>p.revealForPhoto?.()).filter(Boolean);
            try{
                const src=capture(job);
                if(!src)return false;
                photos.unshift({id:++serial,bot:job.bot,src,time:Date.now()});
                if(photos.length>10)photos.pop();
                return true;
            }catch{return false;}finally{restore.forEach(fn=>fn());}
        },
        get active(){return actors.size>0;},dispose(){clear();disposeFallback();scene.remove(group);}};
}
