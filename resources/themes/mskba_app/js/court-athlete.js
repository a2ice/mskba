import {behindReleaseTime,behindDuration} from './court-directed-pass.js';
import {gaitAdvance,gaitTarget} from './court-recovery.js';
import {twoStepState,boundHeight} from './court-two-step.js';
import {warmupHop,fatigueWeight} from './court-warmup-extra.js';
import * as THREE from 'three';
import {fitOwner} from './court-face.js';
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
const jumperPeak=.65,jumperRelease=.61,loadEnd=.31;
const jumperHeight=(t,h)=>Math.max(0,h-4.905*(t-jumperPeak)**2);
const shotHalfFlight=Math.sqrt(releaseLift/4.905);
import {dunkLiftFor,alleyRelease,jumpCm,clearance as dunkClearance} from './court-finishes.js';
export {dunkClearance};
export const dunkForward=.40;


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
export function createAthlete(parent,id,accent,request=()=>{},visibility=null){
    const feet=V(), grip=V(), offset=V(), direction=V();
    const course=V();
    let attentionYaw=0,attentionBody=0;
    const wrapStart=V();
    let push=0,showPass=0,showSide=1,behindPass=0,catching=false,catchTime=0,passWanted=false,passSignal=0,callSide=-1,callSideChosen=false;
    const catchTarget=V(0,1.95,.40);
    let throwPhase=0,throwHand=-1,throwFollow=0;
    const amplitude=()=>.93-.14*run-.16*shield;
    const tempo=()=>.86+.25*gait+.18*run+.16*shield;
    let flight=0,lift=0,quickRelease=false,windup=0,landing=0;
    let support=0,supportVelocity=0,supported=false;
    let windupDuration=.24;
    const landingDuration=.20;
    let layupHand=-1,layupStyle="floater",exhaustion=0,warmupTime=0;
    let layupLift=.708,layupApex=.92,layupEnd=1.48;
    let layupTakeoff=.54,finishGroundFraction=null,finishForward=dunkForward;
    const layupHeight=t=>t<layupTakeoff?boundHeight(t,layupTakeoff):Math.max(0,layupLift-4.905*(t-layupApex)**2);
    let runningJump=0,dunkHand=0,dunkLift=1,dunkStyle="two-step",dunkRelease=.84,dunkLeg=-1;
    const dunkInitial=hand.clone();
    const dunkAir=()=>Math.sqrt(2*dunkLift/9.81);
    const dunkTakeoff=()=>dunkRelease-dunkAir();
    let hang=0,rotation=0,weight=80,buildJump=85,travel=0,rimY=3.05,extensionLimit=.52;
    const dunkEnd=()=>dunkRelease+hang+dunkAir()+.15;
    const hangBlend=t=>hang?smooth(t/.12)*(1-smooth((t-hang)/.16)):0;
    const dunkHeight=t=>{
        if(dunkStyle==='two-step'&&t<dunkTakeoff())return boundHeight(t,dunkTakeoff());
        const dt=t-dunkRelease;
        if(!hang||dt<0)return Math.max(0,dunkLift-4.905*dt*dt);
        const suspended=Math.max(.08,rimY-.12-2.09*height);
        return Math.max(0,THREE.MathUtils.lerp(dunkLift,suspended,smooth(dt/.16))-4.905*Math.max(0,dt-hang)**2);
    };
    let duration=.66;
    let height=1,width=.90,buildWidth=1,firstPerson=false,block=0,blockingJump=false;
    let model=null,ring=null,shade=null,heading=0,stride=0,gait=0,pickup=-1,shot=-1,time=0;
    const pickupOffset=V();
    let run=0,shield=0,turn=0,guard=0,side=-1,trick=0,phase=0,finish=0,contest=0;
    const pivotTurn=()=>finish===2&&rotation?rotation*(smooth((shot-dunkTakeoff()+.09)/(dunkAir()+.06))-smooth((shot-dunkTakeoff()+.34)/.24)):0;
    const headingNow=()=>heading+turn+pivotTurn()-(Math.abs(trick)===1?trick*Math.PI*2*smooth(phase):0);
    let stagedPose=null,poseDirty=false;
    let fitting=null,style=null,loading=null,jerseyNumber=String(id).padStart(2,"0"),fixedNumber=null;
    function replaceModel(assets){
        if(style?.useKitNumber&&assets?.kit?.numberEnabled&&assets.kit.number!=null){
            fixedNumber=String(assets.kit.number).padStart(2,'0');jerseyNumber=fixedNumber;
        }
        const next=createPlayer(id,accent,{...style,fixedNumber,gameNumber:jerseyNumber},assets,!!visibility,request);next.setNumber(jerseyNumber);
        if(model){model.releaseGraphics();releaseNodes([model.root]);}
        model=next;
        if(visibility){model.root.visible=false;poseDirty=true;}
        parent.add(model.root);
    }
    function build(){
        if(style?.image||style?.kit||style?.uniformImage||style?.faceInputs?.front||style?.faceInputs?.left||style?.faceInputs?.right){
            const controller=loading=new AbortController();
            loadAppearance({...style,fixedNumber,gameNumber:jerseyNumber},controller.signal,visibility?.appearanceCache).catch(()=>({})).then(assets=>{
                if(controller.signal.aborted)return;
                loading=null;
                replaceModel(assets);
                request();
                if(style?.faceInputs&&(assets.figure||Object.keys(style.faceInputs).length)){
                    fitting=controller;
                    fitOwner(style,assets.figure,controller.signal).then(fit=>{
                        if(controller.signal.aborted||!fit)return;
                        replaceModel({...assets,fit});request();
                    }).catch(()=>{}).finally(()=>{if(fitting===controller)fitting=null;});
                }
            });
        }else replaceModel();
        ring=new THREE.Mesh(new THREE.RingGeometry(.46,.51,40),new THREE.MeshBasicMaterial({color:accent,side:THREE.DoubleSide,toneMapped:false}));
        shade=new THREE.Mesh(new THREE.CircleGeometry(.37,24),new THREE.MeshBasicMaterial({color:0x151515,opacity:.11,transparent:true,depthWrite:false}));
        ring.rotation.x=shade.rotation.x=-Math.PI/2;
        ring.userData.gameOverlay=true;
        parent.add(ring,shade);
    }
    function reset(home,cfg){
        throwPhase=throwFollow=0;push=showPass=behindPass=catchTime=runningJump=passSignal=0;passWanted=catching=false;course.setScalar(0);gatherTime=-1;flight=lift=windup=landing=0;quickRelease=false;
        support=supportVelocity=0;supported=false;duration=.66;
        feet.copy(home).setY(0);
        feet.x+=(id%2===0?1:-1)*Math.min(3,cfg.L*.22);
        heading=angle(direction.subVectors(home,feet));
        blockingJump=false;block=stride=gait=run=shield=turn=guard=trick=phase=finish=contest=0;side=-1;pickup=shot=-1;
    }
    function face(vector,dt=null){
        if(!vector.lengthSq())return;
        if(dt==null)heading=angle(vector);
        else heading=wrap(heading+THREE.MathUtils.clamp(wrap(angle(vector)-heading),-5.8*dt,5.8*dt));
        turn=guard=0;
    }
    function release(){
        if(finish){const point=V();carry(point,false,0);return point;}
        if(isJumper())return V(-.078*width,2.105*height+jumperHeight(jumperRelease,jumpHeight)+support,.500*width).applyAxisAngle(up,heading).add(feet);
        return V(0,2.035*height+(quickRelease?lift:releaseLift)+support,.32).applyAxisAngle(up,heading).add(feet);
    }
    function walk(vector,metres,dt){
        const speed=dt>0?metres/dt:0;
        run+=(smooth((speed-2.38)/1.14)-run)*(1-Math.exp(-dt*12));
        if(run<.001)run=0;
        gait+=(gaitTarget(speed)-gait)*(1-Math.exp(-dt*20));
        if(metres)gait=Math.max(.35,gait);
        if(gait<.002)gait=0;
        if(!metres)return;
        course.copy(vector);
        heading=wrap(heading+THREE.MathUtils.clamp(wrap(angle(vector)-heading),-7.5*dt,7.5*dt));
        feet.addScaledVector(vector,metres);
        stride=(stride+gaitAdvance(metres,strideLength(run),width,gait))%1;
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
        if(!supported&&support>0&&!flight&&!windup){
            supportVelocity+=9.81*dt;support=Math.max(0,support-supportVelocity*dt);
            if(!support)supportVelocity=0;
        }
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
        if(throwFollow>0){throwFollow=Math.max(0,throwFollow-dt);throwPhase=throwFollow? .67+.33*(1-throwFollow/.28):0;}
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
            const peak=finish===2?dunkRelease:finish?layupApex:jumperRelease;
            shot=(finish||isJumper())&&shot<peak?Math.min(peak,shot+dt):shot+dt;
            if(shot>=(finish===2?dunkEnd():finish?layupEnd:isJumper()?1.24:1.48)){shot=-1;finish=0;quickRelease=false;side=-1;}
        }
    }
    // A held shot shares the gathering pose, without starting the release clock.
    let gatherTime=-1,mid=false,jumpHeight=.32;
    const isJumper=()=>mid&&shot>=0&&!finish&&!quickRelease;
    const poseTime=()=>shot>=0?shot:gatherTime;
    function poseParams(dribbling,held,clock){
        const actualShot=poseTime();
        const shot=finish===2?actualShot/dunkRelease*.57:finish===1?actualShot/layupApex*.57:actualShot;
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
        const wrapTime=behindDuration-behindPass;
        const behindPush=behindPass>0?smooth(wrapTime/.10)*smooth(behindPass/.18):0;
        if(shot>=0){
            gather=smooth((shot-.05)/.28)*(1-smooth((shot-1.04)/.44));
            extend=smooth((shot-.47)/.19);
            follow=smooth((shot-.63)/.13);
            dip=Math.sin(Math.PI*THREE.MathUtils.clamp((shot-.06)/.44,0,1))**2+
                .78*Math.sin(Math.PI*THREE.MathUtils.clamp((shot-releaseTime-shotHalfFlight)/.24,0,1))**2;
            // The rendered ball and launch solver share the same apex.
            jump=Math.max(0,releaseLift-4.905*(shot-releaseTime)**2);
            if(finish){
                drive=Math.sin(Math.PI*THREE.MathUtils.clamp((shot-.14)/.82,0,1));
                gather=smooth(shot/.23)*(1-smooth((shot-.7)/.34));
                extend=smooth((shot-.25)/.29);follow=smooth((shot-.54)/.15);
                dip=.8*Math.sin(Math.PI*THREE.MathUtils.clamp(shot/.24,0,1))**2+.48*Math.sin(Math.PI*THREE.MathUtils.clamp((shot-.97)/.15,0,1))**2;
                reach=1-smooth((shot-.14)/.22);
                jump=finish===2?dunkHeight(actualShot):layupHeight(actualShot);
            }
            if(!finish)reach=1-smooth((shot-.34)/.21);
            grip.lerp(V(-.078,1.35,.405),smooth((shot-.06)/.29));
            grip.lerp(V(-.074,1.77,.314),smooth((shot-.34)/.18));
            if(finish===2){
                // First raise the ball outside the cylinder, then extend forward
                // over the opening. The ball follows the same pose as the hands.
                const airProgress=THREE.MathUtils.clamp((actualShot-dunkTakeoff())/dunkAir(),0,1);
                const dunkReach=(rimY+dunkClearance-dunkLift)/height;
                const gatherProgress=smooth(actualShot/Math.min(.15,dunkTakeoff()));
                grip.copy(dunkInitial).lerp(V(0,1.18,.40),gatherProgress);
                grip.lerp(V(dunkHand*.24,1.66,.25),smooth(airProgress/.48));
                grip.lerp(V(dunkHand*.12,dunkReach,.18),smooth((airProgress-.38)/.36));
                grip.lerp(V(0,dunkReach,finishForward),smooth((airProgress-.73)/.26));
                grip.lerp(V(0,1.78,.42),smooth((actualShot-dunkRelease)/.19));
            }else if(finish===1){
                const rise=smooth((actualShot-layupTakeoff)/(layupApex-layupTakeoff));
                grip.copy(dunkInitial).lerp(V(0,1.18,.40),smooth(actualShot/.11));
                if(layupStyle==='floater')grip.lerp(V(layupHand*.13,1.78,.31),smooth(rise/.64)).lerp(V(layupHand*.13,2.095,Math.min(.34,extensionLimit)),rise);
                else {
                    const load=smooth((actualShot-layupTakeoff+.14)/.14);
                    const lift=smooth((actualShot-layupTakeoff)/(layupApex-layupTakeoff));
                    grip.lerp(V(layupHand*.18,1.04,.36),load);
                    grip.lerp(V(layupHand*.25,1.99,Math.min(.52,extensionLimit)),lift);
                    grip.z+=.054*Math.sin(Math.PI*lift);
                }
            }else grip.lerp(V(0,2.035,.32),smooth((shot-.52)/.14));
        }
        // Set the feet, sink into the hips, bring the ball past the shooting
        // shoulder, then release on the rise. The guide hand peels away first.
        const jumper=!finish&&shot>=0&&mid&&!quickRelease;
        let elevation=0;
        if(jumper){
            const takeoff=jumperPeak-Math.sqrt(jumpHeight/4.905),land=2*jumperPeak-takeoff;
            const load=smooth(shot/.205)*(1-smooth((shot-.205)/(takeoff-.205)));
            const cushion=smooth((shot-land+.025)/.1)*(1-smooth((shot-land-.075)/.195));
            dip=1.28*load+.92*cushion;
            jump=jumperHeight(shot,jumpHeight);
            elevation=jump/jumpHeight;
            reach=0;gather=smooth(shot/.105)*(1-smooth((shot-.812)/.365));
            extend=smooth((shot-.455)/.155);
            follow=smooth((shot-jumperRelease)/.115);
            grip.copy(chest).lerp(V(-.105,1.08,.42),smooth(shot/.17));
            grip.lerp(V(-.13,1.48,.285),smooth((shot-.16)/.12));
            grip.lerp(V(-.112,1.81,.365),smooth((shot-.27)/.10));
            grip.lerp(V(-.078,2.105,.500),extend);
        }
        const jumpLoad=windup>0?Math.sin(Math.PI*windup/windupDuration)**2:0;
        const airborne=finish||shot>=0?0:THREE.MathUtils.clamp(lift/(4.905*duration*duration/4),0,1);
        dip+=THREE.MathUtils.lerp(1.35,.48,runningJump)*jumpLoad;
        if(landing>0)dip+=THREE.MathUtils.lerp(1.12,.64,runningJump)*Math.sin(Math.PI*landing/landingDuration)**2;
        if(!finish&&(quickRelease||lift>0||flight>0||windup>0||landing>0))jump=lift;
        else if(shot<0){
            const t=(stride+1)%.5;
            const air=THREE.MathUtils.clamp((t-supportPhase)/(.5-supportPhase),0,1);
            jump+=run*gait*.032*4*air*(1-air);
        }
        const catchPose=shot>=0?0:catchTime>0?smooth(catchTime/.32):catching?(windup>0?smooth(1-windup/windupDuration):flight>0?1:0):0;
        const pickupGrip=pickup<0?0:smooth(pickup/.58);
        const twoHand=behindPass>0?1-smooth(wrapTime/.10):throwPhase>0?0:finish===1&&held?1-smooth((actualShot-layupTakeoff)/.14):pickup>=0?pickupGrip:held&&!dribbling&&!trick&&!finish?(1-gather)*(1-fakePush):0;
        if(twoHand&&flight>0&&shot<0)grip.y+=.09*airborne;
        if(catchPose)grip.lerp(catchTarget,held?catchPose:1);
        const dunkGather=finish===2&&held&&dunkStyle!=='alley'?(dunkStyle==='two-step'?1:smooth(actualShot/.11))*(1-smooth((actualShot-dunkTakeoff())/.17)):0;
        const dunkSteps=finish===2&&dunkStyle==='two-step'&&actualShot<dunkTakeoff()?1:0;
        const dunkStride=finish===2?(actualShot/Math.max(.1,dunkTakeoff())+.5)%1:0;
        const layupSteps=finish===1&&actualShot<layupTakeoff?1:0;
        const scoop=finish===1&&layupStyle==='extended';
        const palmTurn=scoop?smooth((actualShot-layupTakeoff)/(layupApex-layupTakeoff)):0;
        const layupAir=finish===1?smooth((actualShot-layupTakeoff)/.11)*(1-smooth((actualShot-layupApex-.17)/.23)):0;
        const hanging=finish===2?hangBlend(actualShot-dunkRelease):0;
        const twoStep=finish===1?twoStepState(actualShot,layupTakeoff,layupApex,2*layupApex-layupTakeoff):finish===2&&dunkStyle==='two-step'?twoStepState(actualShot,dunkTakeoff(),dunkRelease,dunkRelease+dunkAir()+hang):null;
        const steps=layupSteps||dunkSteps;
        const approach=steps?actualShot/(layupSteps?layupTakeoff:dunkTakeoff()):0;
        const blocking=Math.sin(Math.PI*block/.6);
        // The defensive jump uses the same ballistic lift as every jump.
        // Feet and ball stay in world metres. Convert the grip target to model space.
        if(shot<0)grip.y=.12+(grip.y-.12)*height;
        else grip.y*=height;
        grip.x/=width;grip.z/=width;grip.y/=height;
        if(dribbling)grip.y-=jump/height;
        if(throwPhase>0&&held){
            const wind=smooth(throwPhase/.30),swing=smooth((throwPhase-.30)/.37);
            grip.lerp(V(throwHand*.35,1.55,-.26),wind);
            grip.lerp(V(throwHand*.22,1.68,.64),swing);
            grip.y+=Math.sin(Math.PI*swing)*.24;
        }
        if(behindPass>0){
            // Gather on the owning side, sweep around the hip, then follow through.
            const gather=smooth(wrapTime/.13);
            const t=THREE.MathUtils.clamp((wrapTime-.13)/(behindReleaseTime-.13),0,1);
            const arc=t*1.79,follow=smooth((wrapTime-behindReleaseTime)/.20);
            grip.copy(wrapStart).lerp(V(side*(.46*Math.cos(arc)-.08*follow),1.04-.085*Math.sin(Math.PI*t)+.06*follow,.105*(1-t)-.37*Math.sin(arc)),gather);
        }
        const toe=shot<0&&warmupHop(warmupTime);
        if(toe){jump=toe.lift;dip=toe.load;}
        // Warm-up jumps use the same windup, ballistic flight and landing as a game jump.
        return {time,scoop,palmTurn,jumper,guidePeak:jumper?smooth((shot-.27)/.10):0,elevation,hanging,steps,twoStep,approach,groundTravel:travel/width,throwPhase,throwHand,jumpLoad,airborne,pickupGrip,passSignal:!held&&!dribbling&&pickup<0&&shot<0?passSignal:0,catchPose,twoHand,lateral,longitudinal,push:Math.sin(Math.PI*push/.36),fakePush,showSide,behindPush,blocking,walking:finish===1?layupSteps:finish===2?dunkSteps:gait*(1-.85*spin)*(flight>0?0:1),runningJump:runningJump*airborne,stride:finish===1?(actualShot/layupTakeoff+.5)%1:finish===2?dunkStride:stride,reach,bend,ball:grip,beat,gather,extend,dip,follow,jump,run:finish===1?layupSteps:finish===2?dunkSteps:run,shield,side:controlSide,transfer,leg,drive,spin,spinSide,layupAir,layupHand,exhaustion,warmupTime,dunk:finish===2,dunkHand,dunkGather,dunkLeg,dunkHop:finish===2&&dunkStyle==="hop"?Math.sin(Math.PI*THREE.MathUtils.clamp((actualShot-dunkTakeoff())/(2*dunkAir()),0,1)):0,dunkMotion:finish===2?smooth((actualShot-dunkTakeoff())/.17)*(1-smooth((actualShot-dunkRelease-hang-.12)/.2)):0,dunkFollow:finish===2?smooth((actualShot-dunkRelease)/.16):0,contest};
    }
    function carry(pos,dribbling,clock){
        const {jump}=poseParams(dribbling,true,clock);
        pos.copy(grip).multiply(V(width,height,width)).applyAxisAngle(up,headingNow()).add(feet);pos.y+=jump+support;
    }
    function hideVisual(){if(model)model.root.visible=false;if(shade)shade.visible=false;if(ring)ring.visible=false;}
    function showVisual(){
        if(!model||!stagedPose)return;
        if(model.headLoading){hideVisual();return;}
        model.root.visible=true;if(shade)shade.visible=true;
        if(ring)ring.visible=stagedPose.selected&&!firstPerson;
    }
    function ensurePose(query=false){
        if(!stagedPose||!model||!poseDirty)return;
        const {selected,dribbling,held,clock,spectator}=stagedPose;
        applyPose(selected,dribbling,held,clock,spectator);
        poseDirty=false;visibility?.notePose(query);
    }
    const visualActor={
        firstPerson:()=>firstPerson,
        headDiameter:()=>.24*height,detail:()=>model?.detail??'full',setDetail:value=>model?.setDetail(value),mergedCalls:()=>model?.mergedCalls??0,
        bounds(sphere){
            sphere.center.copy(feet);sphere.center.y+=height*1.05+Math.max(0,api.lift);
            // Deliberately larger than the torso: include the hand and fall pose.
            sphere.radius=Math.max(1.6,height*1.85,width*1.6);
        },
        present(visible){
            if(!visible){hideVisual();return;}
            ensurePose();showVisual();
        },
        photo(visible){
            const root=model?.root,oldRoot=root?.visible,oldShade=shade?.visible,oldRing=ring?.visible;
            const oldDetail=model?.detail;let undo=()=>{};
            const restore=()=>{undo();if(oldDetail)model?.setDetail(oldDetail);if(root)root.visible=oldRoot;if(shade)shade.visible=oldShade;if(ring)ring.visible=oldRing;};
            try{
                if(visible)model?.setDetail('full');
                visualActor.present(visible);
                if(visible)undo=revealForPhoto();
                return restore;
            }catch(e){restore();throw e;}
        }
    };
    function render(dt,selected,dribbling,held,clock,visible,spectator=null){
        if(!visible){stagedPose=null;poseDirty=false;visibility?.forget(visualActor);hideVisual();return;}
        if(!model&&!loading)build();
        if(!model){hideVisual();return;}
        time+=dt;
        if(!visibility){applyPose(selected,dribbling,held,clock,spectator);if(model.headLoading)hideVisual();return;}
        // Advance the same animation clock even when the mesh is not evaluated.
        // Store only the latest state, never replay a backlog of hidden poses.
        stagedPose={selected,dribbling,held,clock,spectator};poseDirty=true;
        visibility.stage(visualActor);
    }
    function applyPose(selected,dribbling,held,clock,spectator=null){
        const params=poseParams(dribbling,held,clock);
        model.root.visible=true;model.firstPerson(firstPerson);shade.visible=true;
        model.root.scale.set(width,height,width);
        // Mass changes the trunk much more than the skull.
        const skull=(.8*height+.2*width)/width;
        model.head.scale.set(skull,1,skull);
        model.root.position.copy(feet).y=params.jump+support;
        model.root.rotation.set(0,headingNow(),0);
        if(params.hanging){
            // Pendulum about the grip. Translate by the inverse of the wrist
            // displacement so the body swings through while both hands stay put.
            const t=shot-dunkRelease;
            const swing=-(dunkStyle==='hop'?.07:.32)*Math.sin(4.85*t)*Math.exp(-1.6*t)*params.hanging;
            const anchor=V(0,2.09*height,.20);
            const correction=anchor.clone().sub(anchor.applyAxisAngle(V(1,0,0),swing));
            model.root.position.add(correction.applyAxisAngle(up,headingNow()));
            model.root.rotateX(swing);
        }
        if(spectator?.fallFront){
            model.root.position.y=Math.max(0,spectator.fallHeight??0);
        }else if(spectator?.fallX||spectator?.fallZ){
            model.root.rotateX(spectator.fallX??0);model.root.rotateZ(spectator.fallZ??0);
            model.root.position.y=Math.max(model.root.position.y,spectator.fallHeight??0);
        }
        if(spectator?.gazeTarget){
            model.root.updateMatrixWorld(true);
            spectator={...spectator,gazeLocal:model.root.worldToLocal(spectator.gazeTarget.clone())};
        }
        if(spectator?.photoTarget){
            model.root.updateMatrixWorld(true);
            spectator={...spectator,phoneLook:model.root.worldToLocal(spectator.photoTarget.clone())};
        }
        if(spectator?.leafletPoint){
            model.root.updateMatrixWorld(true);
            spectator={...spectator,leafletTarget:model.root.worldToLocal(spectator.leafletPoint.clone())};
        }
        model.pose({...params,spectator,attentionYaw,attentionBody});
        if(spectator?.phoneDrop){
            model.root.updateMatrixWorld(true);
            model.phone.position.copy(model.root.worldToLocal(new THREE.Vector3(...spectator.phoneDrop)));
            model.phone.quaternion.copy(model.root.getWorldQuaternion(new THREE.Quaternion()).invert().multiply(new THREE.Quaternion().setFromAxisAngle(V(1,0,0),Math.PI/2)));
            model.phone.visible=true;
        }else if(spectator?.hidePhone)model.phone.visible=false;
        shade.position.copy(feet).y=support+.068;
        ring.position.copy(feet).y=support+.071;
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
        support=supportVelocity=0;supported=false;
        lift=THREE.MathUtils.lerp(Number(a.lift??0),Number(b.lift??0),t);
        quickRelease=!!a.quickRelease;warmupTime=Number(a.warmup??0);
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
        throwPhase=THREE.MathUtils.lerp(a.gesture?.[4]??0,b.gesture?.[4]??0,t);throwHand=a.gesture?.[5]??-1;
        if(b.gesture&&a.gesture){showPass=THREE.MathUtils.lerp(showPass,b.gesture[0],t);behindPass=THREE.MathUtils.lerp(behindPass,b.gesture[2],t);}
        const m=a.motion?.map(Number)??[0,0,0,-1,0,0,0,0];
        [run,shield,turn,side,trick,phase,finish,contest]=m;
        mid=m[11]===5;
        if(mid)jumpHeight=THREE.MathUtils.clamp(m[15]||.36,.3,.36);
        hang=THREE.MathUtils.clamp(m[12]||0,0,2.1);rotation=m[13]||0;travel=m[14]||0;
        extensionLimit=THREE.MathUtils.clamp(m[16]??.52,.1,.52);
        if(finish===1){
            layupHand=m[10]??-1;layupStyle=m[11]===4?'extended':'floater';
            layupLift=THREE.MathUtils.clamp(m[15]??.708,.30,.708);
            layupApex=layupTakeoff+Math.sqrt(2*layupLift/9.81);
        }
        if(finish===2){
            dunkHand=m[10]??0;dunkStyle=['two-step','hop','alley'][m[11]]??'alley';
            dunkLift=dunkLiftFor(3.05,height*1.85);
            dunkRelease=m.length===10?.57:(dunkStyle==='alley'?.16:dunkStyle==='hop'?.25:.54)+dunkAir();
        }
        if(trick&&b.motion?.[4]===trick)phase=THREE.MathUtils.lerp(phase,Number(b.motion[5]),t);
        return true;
    }
    function dispose(){
        visibility?.forget(visualActor);stagedPose=null;poseDirty=false;
        fitting?.abort();fitting=null;loading?.abort();loading=null;
        model?.releaseGraphics();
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
    function revealForPhoto(){
        if(!model||!firstPerson)return ()=>{};
        const states=model.root.children.map(child=>[child,child.visible]);
        model.firstPerson(false);model.phone.visible=false;
        return ()=>{model.firstPerson(firstPerson);for(const [child,visible] of states)child.visible=visible;};
    }
    const api={feet,reset,walk,stopAtBall,collect,tick,face,release,carry,render,snapshot,replay,dispose,
        canSleep(){return !!(model&&stagedPose&&visibility?.outsideMainView(visualActor));},
        noteSleep(spectator=false){visibility?.noteSleep(visualActor,spectator);},
        set attentionYaw(value){attentionYaw=value;},set attentionBody(value){attentionBody=value;},
        orient(vector){heading=angle(vector);},
        setNumber(value){
            if(fixedNumber!==null)return fixedNumber;
            if(jerseyNumber===value)return jerseyNumber;
            jerseyNumber=value;if(style?.kit){dispose();}else model?.setNumber(value);request();return jerseyNumber;
        },get number(){return fixedNumber??jerseyNumber;},
        get fixedNumber(){return fixedNumber;},get numberLocked(){return fixedNumber!==null||!!(style?.useKitNumber&&loading);},
        configure(build,appearance=null){
            weight=THREE.MathUtils.clamp(Number(build?.weight)||80,35,200);buildJump=jumpCm(build?.jump);
            height=build?.height||1;buildWidth=build?.width||1;width=buildWidth*.90;
            if(style!==appearance){dispose();style=appearance;fixedNumber=appearance?.fixedNumber!=null?String(appearance.fixedNumber).padStart(2,"0"):null;if(fixedNumber!==null)jerseyNumber=fixedNumber;}
        },
        leafletGrip(){ensurePose(true);return model?.leafletGrip()??null;},
        spinTip(){ensurePose(true);return model?.spinTip()??null;},
        phonePose(selfie=false){
            ensurePose(true);
            if(!model?.phone.visible)return null;
            model.root.updateMatrixWorld(true);
            const position=model.phone.getWorldPosition(V());
            // Front camera looks at the upper chest just below the eyes.
            // Using the actual animated head transform avoids sideways close-ups.
            const target=model.head.getWorldPosition(V());target.y-=.13*height;
            const direction=selfie?target.sub(position).normalize():V(0,0,1).transformDirection(model.phone.matrixWorld);
            return {position,direction};
        },
        revealForPhoto,
        get loading(){return !!loading||!!model?.headLoading;},
        get receiving(){return catchTime>.12;},
        get callingPass(){return passWanted;},
        facePassHand(point){
            if(callSideChosen)return;
            callSideChosen=true;
            const yaw=headingNow();
            const lateral=(point.x-feet.x)*Math.cos(yaw)-(point.z-feet.z)*Math.sin(yaw);
            // Keep the previous hand near the centre line to avoid flicker.
            if(Math.abs(lateral)>.06)callSide=Math.sign(lateral);
        },
        signalPass(value){if(passWanted!==!!value){passWanted=!!value;callSideChosen=false;request();}},
        exhausted(value){exhaustion=value?1:0;},
        warmup(value){warmupTime=value;},get warmupTime(){return warmupTime;},get replayStyle(){return Object.fromEntries(['uniform_kit','skin_tone','hair_color','hairstyle','headwear','facial_hair','gender','chest_volume'].filter(key=>typeof style?.[key]==='string').map(key=>[key,style[key]]));},
        resumeRun(){if(!finish&&shot>=(isJumper()?1.15:.88)){shot=-1;quickRelease=false;}},
        get height(){return height*1.85;},get widthScale(){return buildWidth;},get physicalWidth(){return width;},
        eyePosition(){ensurePose(true);if(!model)return null;model.root.updateMatrixWorld(true);return model.head.localToWorld(V(0,.12,.105));},
        eyes(value){if(firstPerson!==value){firstPerson=value;poseDirty=!!stagedPose;}},
        windPass(hand,phase){throwHand=hand;throwPhase=phase;throwFollow=0;push=showPass=behindPass=trick=0;gatherTime=-1;catchTime=0;passWanted=false;},
        releaseLongPass(){throwPhase=.67;throwFollow=.28;},
        startBehind(point){
            wrapStart.copy(point).sub(feet).applyAxisAngle(up,-heading);
            wrapStart.x/=width;wrapStart.z/=width;wrapStart.y=(wrapStart.y-support)/height;
            behindPass=behindDuration;trick=phase=push=showPass=catchTime=0;
        },
        cancelLongPass(){throwPhase=throwFollow=behindPass=0;},
        pushPass(behind=false,hand=null){if(hand===-1||hand===1)side=hand;push=behind?0:.36;behindPass=behind?.42:0;trick=phase=showPass=0;},
        gesture(){
            const values=[showPass,showSide,behindPass];
            if(throwPhase)values.push(passSignal,throwPhase,throwHand);else if(passSignal)values.push(passSignal);
            return values.map(n=>Math.round(n*1000)/1000);
        },
        fakePass(side){showSide=side;showPass=.48;},
        get passFake(){return showPass>0?showSide:0;},
        get bounceHeight(){return amplitude()*height;},
        get tempo(){return tempo();},
        block(){blockingJump=true;},
        get blocking(){return block;},
        motion(){return [run,shield,turn,side,trick,phase,finish,contest].map(n=>Math.round(n*1000)/1000);},
        // The ball leaves at the apex. Preserve horizontal velocity until touchdown.
        layupDescent(dt){
            if(finish!==1||shot<layupApex)return 0;
            const air=layupApex-layupTakeoff;
            return (1-(finishGroundFraction??.65))*Math.min(dt,Math.max(0,layupApex+air-shot))/air;
        },
        advance(dt){
            if(finish===1){
                const ground=finishGroundFraction??.65;
                const progress=t=>ground*THREE.MathUtils.clamp(t/layupTakeoff,0,1)+(1-ground)*THREE.MathUtils.clamp((t-layupTakeoff)/(layupApex-layupTakeoff),0,1);
                return progress(shot+dt)-progress(shot);
            }
            if(finish!==2)return smooth((shot+dt-.08)/.49)-smooth((shot-.08)/.49);
            const takeoff=dunkTakeoff(),ground=finishGroundFraction??(dunkStyle==='two-step'?.57:dunkStyle==='hop'?.35:0);
            const progress=t=>ground*THREE.MathUtils.clamp(t/Math.max(.01,takeoff),0,1)+(1-ground)*(dunkStyle==='two-step'?THREE.MathUtils.clamp((t-takeoff)/dunkAir(),0,1):smooth((t-takeoff)/dunkAir()));
            return progress(shot+dt)-progress(shot);
        },
        drop(){throwPhase=throwFollow=0;passWanted=false;passSignal=0;showPass=behindPass=block=catchTime=0;catching=blockingJump=false;gatherTime=-1;flight=lift=windup=landing=0;quickRelease=false;shot=pickup=-1;trick=phase=finish=guard=turn=0;side=-1;},
        gather(seconds,medium=false,cm=buildJump){
            if(seconds>=0&&shot<0){mid=medium;jumpHeight=Math.min(.36,jumpCm(cm)/100);}
            gatherTime=seconds<0?-1:Math.min(mid?loadEnd:.46,seconds);},
        get gathering(){return gatherTime>=0;},
        get landing(){return landing>0;},
        jump(rebound=false,speed=0,cm=buildJump,repeat=false){
            runningJump=THREE.MathUtils.clamp((speed-1.0)/2.5,0,1);
            windupDuration=repeat?.075:THREE.MathUtils.lerp(.24,.075,runningJump);
            duration=2*Math.sqrt(2*jumpCm(cm)/981);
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
        get jumpMotion(){return windup>0||flight>0?1:landing>0?THREE.MathUtils.lerp(.75,1,landing/landingDuration):0;},
        get jumping(){return windup>0||flight>0||landing>0;},
        get lift(){return support+(isJumper()?jumperHeight(shot,jumpHeight):finish===2&&shot>=0?dunkHeight(shot):finish===1&&shot>=0?layupHeight(shot):Math.max(lift,warmupHop(warmupTime)?.lift??0));},
        get descending(){return (flight>0&&flight<duration/2)||landing>0;},
        get supported(){return supported;},
        get supportMoving(){return !supported&&support>0;},
        landOn(y){support=y;supportVelocity=0;supported=true;lift=flight=windup=0;landing=landingDuration;catching=blockingJump=false;},
        leaveSupport(){supported=false;supportVelocity=0;},
        get quickRelease(){return quickRelease&&shot>=0;},
        startShot(kind=0,quick=false,rimHeight=3.05,variant=0,style="two-step",plant=-1,initial=null,plan={}){
            mid=!!plan.mid&&!kind&&!quick;
            jumpHeight=Math.min(.36,jumpCm(plan.jump??buildJump)/100);
            quickRelease=quick;shot=quick?releaseTime:mid?Math.min(loadEnd,plan.charge||0):0;finish=kind;trick=phase=0;
            hang=0;rotation=(plan.turn||0)*Math.PI/180;rimY=rimHeight;
            finishGroundFraction=plan.groundFraction??null;finishForward=plan.forward??dunkForward;layupTakeoff=plan.takeoff??.54;
            travel=(plan.travel||0)*(finishGroundFraction??(kind===1?.65:.57));
            if(kind===1){
                layupHand=variant===1?1:-1;layupStyle=style;
                extensionLimit=THREE.MathUtils.clamp((plan.distance??1.3)-.78,.10,.52);
                layupLift=Math.min(.708,jumpCm(plan.jump??buildJump)/100);
                layupApex=layupTakeoff+Math.sqrt(2*layupLift/9.81);
                layupEnd=2*layupApex-layupTakeoff+.16;
            }
            if(kind===2){
                dunkLift=dunkLiftFor(rimHeight,height*1.85);dunkHand=variant;dunkStyle=style;dunkLeg=plant;
                dunkRelease=style==="alley"?alleyRelease(rimHeight,height*1.85):(style==="hop"?.25:plan.takeoff??.54)+dunkAir();
            }
            if(kind){
                dunkInitial.copy(initial??hand);
                if(initial){dunkInitial.sub(feet).applyAxisAngle(up,-heading);dunkInitial.x=THREE.MathUtils.clamp(dunkInitial.x,-.5,.5);dunkInitial.y=THREE.MathUtils.clamp(dunkInitial.y/height,.12,1.5);dunkInitial.z=THREE.MathUtils.clamp(dunkInitial.z,.15,.65);}
            }
        },
        // Keep the ground contacts and travel curve; change only the release.
        promoteRunningFinish(hand,plant=1){
            if(shot<0||!finish||shot>=layupTakeoff||finish===2&&dunkStyle!=='two-step')return false;
            finish=2;dunkLift=dunkLiftFor(rimY,height*1.85);
            dunkRelease=layupTakeoff+dunkAir();dunkStyle='two-step';dunkHand=hand;dunkLeg=plant;
            rotation=0;hang=0;return true;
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
        get jumpCm(){return buildJump;},get weight(){return weight;},
        get peak(){return dunkRelease;},
        gripRim(seconds){if(finish===2&&dunkHand===0&&seconds)hang=Math.max(0,shot-dunkRelease)+THREE.MathUtils.clamp(seconds,.5,2);},
        get rimLoad(){return finish===2&&hang&&shot>=dunkRelease&&shot<dunkRelease+hang?weight:0;},
        finishFrame(){
            if(mid&&poseTime()>=0&&!finish)return [-1,5,0,0,0,jumpHeight,0];
            return finish?[finish===1?layupHand:dunkHand,['two-step','hop','alley','floater','extended'].indexOf(finish===1?layupStyle:dunkStyle),
                hang,rotation,travel,layupLift,extensionLimit]:[];
        },
        get dunkStyle(){return finish===2?dunkStyle:null;},get dunkHand(){return dunkHand;},
        get preparing(){return shot>=0&&shot<(finish===2?dunkRelease:finish ? layupApex : isJumper()?jumperRelease:releaseTime);},
        get busy(){return behindPass>behindDuration-behindReleaseTime||pickup>=0||shot>=0||throwPhase>0;},get moving(){return throwPhase>0||Math.abs(passSignal)>0||passWanted||catchTime>0||push>0||behindPass>0||showPass>0||windup>0||flight>0||landing>0||block>0||gait>0||run>0||guard>0||turn!==0||!!trick;}};
    return api;
}
