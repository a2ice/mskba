import * as THREE from 'three';
import {loadAppearance} from './court-appearance.js';
import {createPlayer,strideLength,supportPhase} from './court-player-model.js';

const V=(...xyz)=>new THREE.Vector3(...xyz);
const up=V(0,1,0), hand=V(-.424,1.05,.398);
const radius=Math.hypot(hand.x,hand.z);
const chest=V(0,1.26,.43);
const smooth=t=>THREE.MathUtils.smoothstep(t,0,1);
const angle=v=>Math.atan2(v.x,v.z);
const wrap=t=>Math.atan2(Math.sin(t),Math.cos(t));
const releaseTime=.66;
const releaseLift=.19;
const shotHalfFlight=Math.sqrt(releaseLift/4.905);
// Ball centre clearance above the hoop; one shared geometry for all dunk styles.
export const dunkReach=2.21, dunkForward=.40, dunkClearance=.18, maxDunkLift=1.05;
export function dunkLiftFor(rimHeight,playerHeight){
    return Math.max(.22,rimHeight+dunkClearance-dunkReach*playerHeight/1.85);
}


// Shared catch envelope in world metres. Test the hands before the torso:
// a falling rebound need not have horizontal velocity toward the chest.
export function catchInReach(point,velocity,feet,heading,height,lift=0,jumping=false){
    const dx=point.x-feet.x,dz=point.z-feet.z;
    const front=dx*Math.sin(heading)+dz*Math.cos(heading);
    const lateral=dx*Math.cos(heading)-dz*Math.sin(heading);
    const y=point.y-lift,scale=height/1.85;
    if(front<-(jumping?.19:.06)||Math.abs(lateral)>.65*scale||Math.hypot(dx,dz)>.87*scale)return false;
    if(y<(jumping?.95:.48)*scale||y>(jumping?2.16:1.75)*scale)return false;
    if(!jumping&&(front<.10||velocity.x*dx+velocity.z*dz>0&&velocity.y>=0))return false;
    if(jumping&&velocity.y>2.5&&y>1.82*scale)return false;
    // Raised arms reach from shoulder height, not from the player's centre.
    const shoulderY=(jumping?1.50:1.32)*scale;
    return Math.hypot(Math.max(0,Math.abs(lateral)-.20*scale),front,y-shoulderY)<=(jumping?.81:.83)*scale;
}

// One local controller per ball. Spectators use the same pose from the playback buffer.
export function createAthlete(parent,id,accent,request=()=>{}){
    const feet=V(), grip=V(), offset=V(), direction=V();
    const course=V();
    let push=0,showPass=0,showSide=1,behindPass=0,catching=false,catchTime=0,passWanted=false,passSignal=0,callSide=-1;
    const catchTarget=V(0,1.95,.40);
    const amplitude=()=>.93-.14*run-.16*shield;
    const tempo=()=>.86+.25*gait+.18*run+.16*shield;
    let flight=0,lift=0,quickRelease=false,windup=0,landing=0;
    let windupDuration=.24;
    const landingDuration=.20;
    let runningJump=0,dunkHand=0,dunkLift=1,dunkStyle="two-step",dunkRelease=.84,dunkLeg=-1;
    const dunkInitial=hand.clone();
    let groundTravel=0,finishRange=5,surface=0;
    const twoSteps=()=>dunkStyle!=='hop'&&dunkStyle!=='alley';
    const dunkAir=()=>Math.sqrt(2*dunkLift/9.81);
    const dunkTakeoff=()=>dunkRelease-dunkAir();
    const dunkEnd=()=>dunkRelease+dunkAir()+.15;
    const dunkHeight=t=>Math.max(0,dunkLift-4.905*(t-dunkRelease)**2);
    const duration=.66;
    let height=1,width=1,firstPerson=false,block=0,blockingJump=false;
    let model=null,ring=null,shade=null,heading=0,stride=0,gait=0,pickup=-1,shot=-1,time=0;
    const pickupOffset=V();
    let run=0,shield=0,turn=0,guard=0,side=-1,trick=0,phase=0,finish=0,contest=0;
    const headingNow=()=>heading+turn-(Math.abs(trick)===1?trick*Math.PI*2*smooth(phase):0);
    let style=null,loading=null,jerseyNumber=String(id).padStart(2,"0");
    function replaceModel(assets){
        const next=createPlayer(id,accent,style||{},assets);next.setNumber(jerseyNumber);
        if(model)releaseNodes([model.root]);
        model=next;
        parent.add(model.root);
    }
    function build(){
        if(style?.image||style?.kit||style?.uniformImage){
            const controller=loading=new AbortController();
            loadAppearance(style,controller.signal).catch(()=>({})).then(assets=>{
                if(controller.signal.aborted)return;
                loading=null;
                replaceModel(assets);
                request();
            });
        }else replaceModel();
        ring=new THREE.Mesh(new THREE.RingGeometry(.46,.51,40),new THREE.MeshBasicMaterial({color:accent,side:THREE.DoubleSide,toneMapped:false}));
        shade=new THREE.Mesh(new THREE.CircleGeometry(.37,24),new THREE.MeshBasicMaterial({color:0x151515,opacity:.11,transparent:true,depthWrite:false}));
        ring.rotation.x=shade.rotation.x=-Math.PI/2;
        ring.userData.gameOverlay=true;
        parent.add(ring,shade);
    }
    function reset(home,cfg){
        surface=0;
        push=showPass=behindPass=catchTime=runningJump=passSignal=0;passWanted=catching=false;course.setScalar(0);gatherTime=-1;flight=lift=windup=landing=0;quickRelease=false;
        feet.copy(home).setY(0);
        feet.x+=(id%2===0?1:-1)*Math.min(3,cfg.L*.22);
        heading=angle(direction.subVectors(home,feet));
        blockingJump=false;block=stride=gait=run=shield=turn=guard=trick=phase=finish=contest=0;side=-1;pickup=shot=-1;
    }
    function face(vector){heading=angle(vector);turn=guard=0;}
    function release(){
        if(finish){const point=V();carry(point,false,0);return point;}
        return V(0,2.035*height+surface+(quickRelease?lift:releaseLift),.32).applyAxisAngle(up,heading).add(feet);
    }
    function walk(vector,metres,dt){
        const speed=dt>0?metres/dt:0;
        run+=(smooth((speed-2.38)/1.14)-run)*(1-Math.exp(-dt*12));
        if(run<.001)run=0;
        gait+=(Math.min(1,speed/1.6)-gait)*(1-Math.exp(-dt*20));
        if(gait<.002)gait=0;
        if(!metres)return;
        course.copy(vector);
        heading=wrap(heading+THREE.MathUtils.clamp(wrap(angle(vector)-heading),-12*dt,12*dt));
        feet.addScaledVector(vector,metres);
        stride=(stride+metres/(strideLength(run)*width))%1;
    }
    function stopAtBall(pos,dir,distance){
        direction.subVectors(pos,feet).setY(0);
        const along=direction.dot(dir);
        const square=radius*radius-direction.lengthSq()+along*along;
        if(along<=0||square<0)return distance;
        return Math.min(distance,Math.max(0,along-Math.sqrt(square)));
    }
    function collect(pos,maxReach=radius+.015){
        direction.subVectors(pos,feet).setY(0);
        if(direction.length()>maxReach)return false;
        // Face the ground ball so both shoulders are equally far from it.
        side=-1;if(direction.lengthSq()>.0001)heading=angle(direction);
        pickupOffset.copy(direction).applyAxisAngle(up,-heading);
        pickup=0;
        return true;
    }
    function tick(dt){
        if(windup>0){
            windup=Math.max(0,windup-dt);
            if(!windup){flight=duration;if(blockingJump)block=.6;}
        }else if(flight>0){
            flight=Math.max(0,flight-dt);
            lift=4.905*flight*(duration-flight);
            if(!flight){landing=landingDuration;blockingJump=false;catching=false;}
        }else landing=Math.max(0,landing-dt);
        passSignal+=((passWanted?callSide:0)-passSignal)*(1-Math.exp(-dt*18));
        if(!passWanted&&Math.abs(passSignal)<.001)passSignal=0;
        push=Math.max(0,push-dt);showPass=Math.max(0,showPass-dt);behindPass=Math.max(0,behindPass-dt);catchTime=Math.max(0,catchTime-dt);
        block=Math.max(0,block-dt);
        guard=Math.max(0,guard-dt);
        turn+=((guard>0?side*1.04:0)-turn)*(1-Math.exp(-dt*15));
        if(Math.abs(turn)<.001)turn=0;
        if(trick){
            phase+=dt/(Math.abs(trick)===1 ? .59 : .48);
            if(phase>=1){side=-side;trick=phase=0;}
        }
        if(pickup>=0&&(pickup+=dt)>=1.32)pickup=-1;
        if(shot>=0){
            // Sample the exact apex even when a frame spans the release.
            shot=finish&&shot<dunkRelease?Math.min(dunkRelease,shot+dt):shot+dt;
            if(shot>=(finish?dunkEnd():1.48)){shot=-1;finish=0;quickRelease=false;side=-1;}
        }
    }
    // A held shot shares the gathering pose, without starting the release clock.
    let gatherTime=-1;
    const poseTime=()=>shot>=0?shot:gatherTime;
    function poseParams(dribbling,held,clock){
        const actualShot=poseTime();
        const shot=actualShot;
        const air=finish?THREE.MathUtils.clamp((shot-dunkTakeoff())/dunkAir(),0,2):0;
        const approach=finish?THREE.MathUtils.clamp(shot/dunkTakeoff(),0,1):0;
        const bend=pickup<0?0:Math.sin(Math.PI*pickup/1.32)**2;
        let reach=pickup>=0?smooth(pickup/.6):dribbling||held?1:0;
        const beat=dribbling ? .5-.5*Math.cos(Math.PI*2*clock/.48):0;
        const axis=headingNow();
        const lateral=course.x*Math.cos(axis)-course.z*Math.sin(axis);
        const longitudinal=course.z*Math.cos(axis)+course.x*Math.sin(axis);
        let gather=0,extend=0,follow=0,dip=0,jump=0;
        grip.copy(chest);
        if(dribbling)grip.set(Math.abs(hand.x)*side,hand.y,hand.z);
        let transfer=0,leg=0,drive=0,controlSide=side;
        if(pickup>=0){
            const raise=smooth((pickup-.66)/.66);
            grip.x=THREE.MathUtils.lerp(pickupOffset.x,grip.x,raise);
            grip.z=THREE.MathUtils.lerp(pickupOffset.z,grip.z,raise);
            grip.y=THREE.MathUtils.lerp(.12,chest.y,raise);
        }
        if(dribbling){
            const phase=(clock/.48+.5)%1;
            grip.y=.12+amplitude()*4*phase*(1-phase);
            grip.z+=.17*run+.085*beat*longitudinal;
            grip.x+=side*(.053*beat+.041*shield);
        }
        const spin=Math.abs(trick)===1?Math.sin(Math.PI*phase):0;
        const spinSide=spin?-Math.sign(trick):0;
        if(spin){
            // Reverse pivot: protect the ball close to the hip, then bounce
            // it across to the other hand as the back turns to the defense.
            const lane=smooth((phase-.28)/.44);
            grip.x=THREE.MathUtils.lerp(side*(.424+.17*spin),-side*(.424+.17*spin),lane);
            grip.z=THREE.MathUtils.lerp(grip.z,.57,spin);
            grip.y=THREE.MathUtils.lerp(grip.y,.12+.68*Math.abs(2*phase-1),spin);
            controlSide=phase<.5?side:-side;
            // The model lowers its pelvis explicitly by 10 cm during the pivot.
        }
        if(Math.abs(trick)>=2){
            const kind=Math.abs(trick);
            leg=kind===2?Math.sign(trick):0;
            transfer=Math.sin(Math.PI*phase);
            const lane=smooth((phase-.12)/.76);
            grip.x=THREE.MathUtils.lerp(side*.424,-side*.424,lane);
            grip.z=.398+(kind===2?-.49:kind===3 ? .18:-.74)*transfer;
            grip.y=THREE.MathUtils.lerp(grip.y,.12+.93*(1-4*Math.min(phase,1-phase)**2),smooth(Math.min(phase,1-phase)/.18));
            controlSide=phase<.5?side:-side;
        }
        const fakeAge=.48-showPass;
        const fakePush=showPass>0?smooth(fakeAge/.065)*(1-smooth((fakeAge-.25)/.23)):0;
        if(showPass){
            const sweep=smooth((fakeAge-.055)/.105);
            const target=V(showSide*.46*sweep,1.39,.38);
            grip.lerp(target,fakePush);
            reach=1;dip+=.12*fakePush;
        }
        const behindPush=behindPass>0?Math.sin(Math.PI*behindPass/.42):0;
        if(shot>=0&&finish){
            const after=shot-dunkRelease;
            const hop=dunkStyle==='hop';
            const plant=Math.sin(Math.PI*smooth((approach-.64)/.36));
            dip=(hop?1.12:.72)*plant+.84*Math.sin(Math.PI*smooth((after-dunkAir())/.15));
            jump=dunkHeight(shot);
            reach=0;
            grip.copy(dunkInitial).lerp(chest,smooth(shot/Math.min(.13,dunkTakeoff())));
            if(finish===2){
                grip.lerp(V(dunkHand*.24,1.66,.25),smooth(air/.48));
                grip.lerp(V(dunkHand*.12,dunkReach,.18),smooth((air-.38)/.36));
                grip.lerp(V(0,dunkReach,dunkForward),smooth((air-.73)/.26));
            }else if(dunkStyle==='scoop'){
                // Keep the ball low through the first part of the jump.
                grip.lerp(V(dunkHand*.31,1.29,.50),smooth(air/.43));
                grip.lerp(V(dunkHand*.22,1.96,Math.min(.52,finishRange-.69)),smooth((air-.30)/.70));
            }else{
                grip.lerp(V(dunkHand*.14,1.73,.34),smooth(air/.55));
                grip.lerp(V(dunkHand*.13,2.095,Math.min(.34,finishRange-.69)),smooth((air-.44)/.56));
            }
            grip.lerp(V(0,1.72,.42),smooth(after/.25));
        }else if(shot>=0){
            gather=smooth((shot-.05)/.28)*(1-smooth((shot-1.04)/.44));
            extend=smooth((shot-.47)/.19);
            follow=smooth((shot-.63)/.13);
            dip=Math.sin(Math.PI*THREE.MathUtils.clamp((shot-.06)/.44,0,1))**2+
                .78*Math.sin(Math.PI*THREE.MathUtils.clamp((shot-releaseTime-shotHalfFlight)/.24,0,1))**2;
            jump=Math.max(0,releaseLift-4.905*(shot-releaseTime)**2);
            reach=1-smooth((shot-.34)/.21);
            grip.lerp(V(-.078,1.35,.405),smooth((shot-.06)/.29));
            grip.lerp(V(-.074,1.77,.314),smooth((shot-.34)/.18));
            grip.lerp(V(0,2.035,.32),smooth((shot-.52)/.14));
        }
        const jumpLoad=windup>0?Math.sin(Math.PI*windup/windupDuration)**2:0;
        const airborne=finish||shot>=0?0:THREE.MathUtils.clamp(lift/(4.905*duration*duration/4),0,1);
        dip+=THREE.MathUtils.lerp(1.35,.48,runningJump)*jumpLoad;
        if(landing>0)dip+=THREE.MathUtils.lerp(1.12,.64,runningJump)*Math.sin(Math.PI*landing/landingDuration)**2;
        if(quickRelease||lift>0||flight>0||windup>0||landing>0)jump=lift;
        else if(shot<0){
            const t=(stride+1)%.5;
            const air=THREE.MathUtils.clamp((t-supportPhase)/(.5-supportPhase),0,1);
            jump+=run*gait*.032*4*air*(1-air);
        }
        const catchPose=shot>=0?0:catchTime>0?smooth(catchTime/.32):catching?(windup>0?smooth(1-windup/windupDuration):flight>0?1:0):0;
        const pickupGrip=pickup<0?0:smooth(pickup/.58);
        const twoHand=pickup>=0?pickupGrip:held&&!dribbling&&!trick&&!finish?(1-gather)*(1-fakePush):0;
        if(twoHand&&flight>0&&shot<0)grip.y+=.09*airborne;
        if(catchPose)grip.lerp(catchTarget,held?catchPose:1);
        const dunkGather=finish&&dunkStyle!=='alley'?1-smooth(air/.45):0;
        const dunkSteps=finish&&twoSteps()?smooth(approach/.12)*(1-smooth((approach-.92)/.08)):0;
        const dunkMotion=finish?smooth(air/.46)*(1-smooth((air-1.25)/.75)):0;
        const dunkHop=finish&&dunkStyle==='hop'?Math.sin(Math.PI*air/2):0;
        const blocking=Math.sin(Math.PI*block/.6);
        // The defensive jump uses the same ballistic lift as every jump.
        // Feet and ball stay in world metres. Convert the grip target to model space.
        if(shot<0)grip.y=.12+(grip.y-.12)*height;
        else grip.y*=height;
        grip.x/=width;grip.z/=width;grip.y/=height;
        if(dribbling)grip.y-=jump/height;
        jump+=surface;
        return {time,jumpLoad,airborne,pickupGrip,passSignal:!held&&!dribbling&&pickup<0&&shot<0?passSignal:0,catchPose,twoHand,lateral,longitudinal,push:Math.sin(Math.PI*push/.36),fakePush,showSide,behindPush,blocking,walking:finish?dunkSteps:gait*(1-.85*spin)*(flight>0?0:1),runningJump:runningJump*airborne,stride:finish?approach+.27:stride,reach,bend,ball:grip,beat,gather,extend,dip,follow,jump,run:finish?0:run,shield,side:controlSide,transfer,leg,drive,spin,spinSide,dunk:!!finish,dunkHand,dunkGather,dunkLeg,dunkHop,dunkMotion,dunkFollow:finish?smooth((shot-dunkRelease)/.16):0,
            scoop:finish===1&&dunkStyle==='scoop',steps:dunkSteps,approach,groundTravel:groundTravel/width,air,contest};
    }
    function carry(pos,dribbling,clock){
        const {jump}=poseParams(dribbling,true,clock);
        pos.copy(grip).multiply(V(width,height,width)).applyAxisAngle(up,headingNow()).add(feet);pos.y+=jump;
    }
    function render(dt,selected,dribbling,held,clock,visible,spectator=null){
        if(!visible){if(model)model.root.visible=false;if(shade)shade.visible=ring.visible=false;return;}
        if(!model&&!loading)build();
        if(!model){if(shade)shade.visible=ring.visible=false;return;}
        time+=dt;
        const params=poseParams(dribbling,held,clock);
        model.root.visible=true;model.firstPerson(firstPerson);shade.visible=true;
        model.root.scale.set(width,height,width);
        // Mass changes the trunk much more than the skull.
        const skull=(.8*height+.2*width)/width;
        model.head.scale.set(skull,1,skull);
        model.root.position.copy(feet).y=params.jump;
        model.root.rotation.y=headingNow();
        if(spectator?.photoTarget){
            model.root.updateMatrixWorld(true);
            spectator={...spectator,phoneLook:model.root.worldToLocal(spectator.photoTarget.clone())};
        }
        model.pose({...params,spectator});
        shade.position.copy(feet).y=.068+surface;
        ring.position.copy(feet).y=.071+surface;
        ring.visible=selected&&!firstPerson;
        if(selected)ring.material.color.set(held?0x36b96b:accent);
    }
    function snapshot(){
        return [feet.x,feet.z,heading,stride,gait,pickup,poseTime()].map(n=>Math.round(n*1000)/1000);
    }
    function replay(a,b=a,t=0){
        if(!a?.athlete)return false;
        const from=a.athlete.map(Number),to=b?.athlete?.map(Number)??from;
        if(a.resetSerial!==b.resetSerial)t=0;
        const blend=i=>THREE.MathUtils.lerp(from[i],to[i],t);
        surface=THREE.MathUtils.lerp(a.motion?.[14]??0,b.motion?.[14]??0,t);
        lift=Math.max(0,THREE.MathUtils.lerp(Number(a.lift??0),Number(b.lift??0),t)-surface);
        quickRelease=!!a.quickRelease;
        if(from[0]!==to[0]||from[1]!==to[1])course.set(to[0]-from[0],0,to[1]-from[1]).normalize();
        feet.set(blend(0),0,blend(1));
        heading=from[2]+wrap(to[2]-from[2])*t;
        stride=from[3]+((to[3]-from[3]+1.5)%1-.5)*t;
        gait=blend(4);
        pickup=from[5]<0||to[5]<0?from[5]:blend(5);pickupOffset.set(0,0,radius);
        shot=from[6]<0||to[6]<0?from[6]:blend(6);
        block=Number(a.defense?.[0]||0);
        [showPass,showSide,behindPass]=a.gesture??[0,1,0];
        passSignal=THREE.MathUtils.lerp(a.gesture?.[3]??0,b.gesture?.[3]??0,t);
        if(b.gesture&&a.gesture){showPass=THREE.MathUtils.lerp(showPass,b.gesture[0],t);behindPass=THREE.MathUtils.lerp(behindPass,b.gesture[2],t);}
        const m=a.motion?.map(Number)??[0,0,0,-1,0,0,0,0];
        [run,shield,turn,side,trick,phase,finish,contest]=m;
        if(finish){
            dunkHand=m[10]??(finish===1?-1:0);
            dunkStyle=['two-step','hop','alley','floater','scoop'][m[11]]??(finish===2?'alley':'floater');
            groundTravel=m[12]??1.8;finishRange=m[13]??5;
            dunkLeg=-1;
            dunkLift=finish===1?.635:Math.min(maxDunkLift,dunkLiftFor(3.05,height*1.85));
            dunkRelease=dunkStyle==='alley'?.57:(twoSteps()?.58:.25)+dunkAir();
            dunkInitial.copy(chest);
        }
        if(trick&&b.motion?.[4]===trick)phase=THREE.MathUtils.lerp(phase,Number(b.motion[5]),t);
        return true;
    }
    function dispose(){
        loading?.abort();loading=null;
        releaseNodes([model?.root,ring,shade].filter(Boolean));
        model=ring=shade=null;
    }
    function releaseNodes(nodes){
        const resources=new Set();
        for(const node of nodes){
            parent.remove(node);
            node.traverse(obj=>{
                if(!obj.isMesh)return;
                resources.add(obj.geometry);resources.add(obj.material);
                if(obj.material.map)resources.add(obj.material.map);
                if(obj.isInstancedMesh)obj.dispose();
            });
        }
        resources.forEach(r=>r.dispose());
    }
    return {feet,reset,walk,stopAtBall,collect,tick,face,release,carry,render,snapshot,replay,dispose,
        orient(vector){heading=angle(vector);},
        setNumber(value){if(jerseyNumber===value)return;jerseyNumber=value;model?.setNumber(value);request();},get number(){return jerseyNumber;},
        configure(build,appearance=null){
            height=build?.height||1;width=build?.width||1;
            if(style!==appearance){dispose();style=appearance;}
        },
        spinTip(){return model?.spinTip()??null;},
        phonePose(selfie=false){
            if(!model?.phone.visible)return null;
            model.root.updateMatrixWorld(true);
            return {position:model.phone.getWorldPosition(V()),direction:V(0,0,selfie?-1:1).transformDirection(model.phone.matrixWorld)};
        },
        revealForPhoto(){
            if(!model||!firstPerson)return ()=>{};
            const states=model.root.children.map(child=>[child,child.visible]);
            model.firstPerson(false);
            model.phone.visible=false;
            return ()=>{for(const [child,visible] of states)child.visible=visible;};
        },
        get loading(){return !!loading;},
        get receiving(){return catchTime>.12;},
        get callingPass(){return passWanted;},
        signalPass(value,point=null){
            if(passWanted===!!value)return;
            passWanted=!!value;
            if(passWanted&&point){
                const yaw=headingNow();
                const lateral=(point.x-feet.x)*Math.cos(yaw)-(point.z-feet.z)*Math.sin(yaw);
                callSide=lateral>0?1:-1;
            }
            request();
        },
        resumeRun(){if(!finish&&shot>=.88){shot=-1;quickRelease=false;}},
        get height(){return height*1.85;},
        eyes(value){firstPerson=value;},
        pushPass(behind=false){push=behind?0:.36;behindPass=behind?.42:0;trick=phase=showPass=0;},
        gesture(){
            const values=[showPass,showSide,behindPass];
            if(passSignal)values.push(passSignal);
            return values.map(n=>Math.round(n*1000)/1000);
        },
        fakePass(side){showSide=side;showPass=.48;},
        get passFake(){return showPass>0?showSide:0;},
        get bounceHeight(){return amplitude()*height;},
        get tempo(){return tempo();},
        block(){blockingJump=true;},
        get blocking(){return block;},
        motion(){return [run,shield,turn,side,trick,phase,finish,contest].map(n=>Math.round(n*1000)/1000);},
        finishMotion(){
            return finish?[dunkHand,['two-step','hop','alley','floater','scoop'].indexOf(dunkStyle),groundTravel,finishRange]:[];
        },
        advance(dt){
            const takeoff=dunkTakeoff(),ground=twoSteps()?.61:dunkStyle==='hop'?.35:0;
            const progress=t=>ground*Math.min(1,t/takeoff)+(1-ground)*smooth((t-takeoff)/dunkAir());
            return progress(shot+dt)-progress(shot);
        },
        drop(){passWanted=false;passSignal=0;showPass=behindPass=block=catchTime=0;catching=blockingJump=false;gatherTime=-1;flight=lift=windup=landing=0;quickRelease=false;shot=pickup=-1;trick=phase=finish=guard=turn=0;side=-1;},
        gather(seconds){gatherTime=seconds<0?-1:Math.min(.46,seconds);},
        get gathering(){return gatherTime>=0;},
        jump(rebound=false,speed=0){
            runningJump=THREE.MathUtils.clamp((speed-1.0)/2.5,0,1);
            windupDuration=THREE.MathUtils.lerp(.24,.075,runningJump);
            windup=windupDuration;flight=lift=landing=0;catching=rebound;catchTime=0;
            catchTarget.set(0,1.95,.40);
        },
        get catching(){return catching&&!blockingJump;},
        trackCatch(point){
            if(!catching)return;
            catchTarget.copy(point).sub(feet).applyAxisAngle(up,-headingNow());
            catchTarget.y=(catchTarget.y-lift)/height;
            catchTarget.x=THREE.MathUtils.clamp(catchTarget.x,-.55,.55);
            catchTarget.y=THREE.MathUtils.clamp(catchTarget.y,1.05,2.1);
            catchTarget.z=THREE.MathUtils.clamp(catchTarget.z,.30,.68);
        },
        receiveCatch(point){
            catchTarget.copy(point).sub(feet).applyAxisAngle(up,-headingNow());
            catchTarget.y=.12+(catchTarget.y-lift-.12)/height;
            catching=passWanted=false;passSignal=0;catchTime=.32;
        },
        get flightRemaining(){return flight;},
        get jumpProgress(){return windup>0?0:1-flight/duration;},
        get jumpMotion(){return windup>0||flight>0?1:landing>0?THREE.MathUtils.lerp(.75,1,landing/landingDuration):0;},
        get jumping(){return windup>0||flight>0||landing>0;},
        setSurface(y){surface=y;},get surface(){return surface;},
        get lift(){return surface+(finish&&shot>=0?dunkHeight(shot):lift);},
        get quickRelease(){return quickRelease&&shot>=0;},
        startShot(kind=0,quick=false,rimHeight=3.05,variant=0,style="two-step",plant=-1,initial=null,travel=0,range=5){
            quickRelease=quick;shot=quick?releaseTime:0;finish=kind;trick=phase=0;
            if(kind){
                dunkLift=kind===1?.635:dunkLiftFor(rimHeight,height*1.85);
                dunkHand=variant;dunkStyle=style;dunkLeg=plant;
                groundTravel=travel*.61;finishRange=range;
                dunkRelease=style==="alley"?.57:(twoSteps()?.58:.25)+dunkAir();
                dunkInitial.copy(initial??hand);
                if(initial){dunkInitial.sub(feet).applyAxisAngle(up,-heading);dunkInitial.x=THREE.MathUtils.clamp(dunkInitial.x,-.5,.5);dunkInitial.y=THREE.MathUtils.clamp(dunkInitial.y/height,.12,1.5);dunkInitial.z=THREE.MathUtils.clamp(dunkInitial.z,.15,.65);}
            }
        },
        get heading(){return heading;},get side(){return side;},
        get feint(){return trick;},
        fake(kind){if(trick||shot>=0||pickup>=0)return;trick=kind;phase=0;},
        brace(){guard=.62;},
        pressure(close,defending,dt){
            const alpha=1-Math.exp(-dt*13);
            shield+=((close||guard>0?1:0)-shield)*alpha;
            contest+=((defending?1:0)-contest)*alpha;
            if(shield<.001)shield=0;
            if(contest<.001)contest=0;
        },get picking(){return pickup>=0;},
        get shotTime(){return shot;},
        get dunkStyle(){return finish===2?dunkStyle:null;},get dunkHand(){return dunkHand;},
        get preparing(){return shot>=0&&shot<(finish?dunkRelease:releaseTime);},
        get busy(){return pickup>=0||shot>=0;},get moving(){return Math.abs(passSignal)>0||passWanted||catchTime>0||push>0||behindPass>0||showPass>0||windup>0||flight>0||landing>0||block>0||gait>0||run>0||guard>0||turn!==0||!!trick;}};
}
