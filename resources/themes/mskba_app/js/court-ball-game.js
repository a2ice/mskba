import {createCourtView} from './court-view.js';
import {createCourtBench,benchTravel} from './court-bench.js';
import {createContact,createDuel,crossStroke,runningFinish} from './court-duel.js';
import {createAthlete,catchInReach,dunkLiftFor,maxDunkLift,dunkForward} from './court-athlete.js';
import * as THREE from 'three';
import {layupFlight,passSpeed,assistedVelocity,dribbleSpeed,intendedTarget,shotProfile,attemptProfile} from './court-game-rules.js';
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

// Use the very same dimensions as the painted free-throw and three-point lines.
export function pointsForShot(origin,ringX,{freeThrowX,keyHalfWidth,threePointRadius,inside}) {
    // A small tolerance makes the free-throw line selectable by mouse or touch.
    if(Math.abs(origin.x-freeThrowX)<=.35 && Math.abs(origin.z)<=keyHalfWidth)return 1;
    const forward=(origin.x-ringX)*inside;
    const distance=forward>=0?Math.hypot(forward,origin.z):Math.abs(origin.z);
    // The line itself counts as two points (painted width .055m).
    return distance>threePointRadius+.0275?3:2;
}

export function createCourtBall({stage,scene,camera,orbit,request,reduce,onScore=()=>{},onHoopContact=()=>{},onShot=()=>{},atlasUrl=defaultAtlas,ballId=1,getSkills=()=>null,startAttempt=()=>null,teamRim=()=>null,sharedBall=()=>false,dualBalls=()=>false,canShoot:matchCanShoot=()=>true,canClaim=()=>true,teamBallMode=()=>false,catchBench=()=>false,benchBoxes=()=>[],reserveJump=()=>null,releaseJump=()=>{},pickBall=()=>{},portrait=()=>null,portraitFallback=()=>null,peers=()=>[],isBot=()=>false,isRemoteControlled=()=>false,menu=()=>{},closeView=()=>false,exit=()=>{},isSelected=()=>true,onBlur=()=>{},onSelect=()=>{},onAimChange=active=>{orbit.enabled=!active;}}) {
    const accent=['#e98a32','#428eea','#48aa6d','#bc4545'][ballId-1]||'#e98a32';
    const group=new THREE.Group();scene.add(group);
    const athlete=createAthlete(group,ballId,accent,request);
    let actorEnabled=true,seatState=null,alley=null,alleyTarget=null,retreat=null,spareBall=false,footPass=false,fingerSpin=false,fingerBall=null;
    const canShoot=()=>spareBall||matchCanShoot();
    const canReceive=p=>spareBall?p.id===1:!p.spareBall&&canClaim(p.id);
    const feet=athlete.feet,contact=createContact(ballId,athlete,peers);
    let parked=false,defending=false,guardPoint=null,drive=null,lastFinish=null,lastDunk=null,remotePush=[0,0],idleTime=0;
    let runningTime=0,stoppedByContact=false,defenseAge=0,defenseFrame=-1;
    let door=null,headingLock=null,swipe=0,recovery=0,exitPending=false,blocked=false;
    const tmpDoor=new THREE.Vector3();
    function constrain(end){
        // The wall geometry owns the opening, including mirrored end walls and fences.
        const margin=door&&!isBot() ? .06 : .34;
        end.x=THREE.MathUtils.clamp(end.x,-cfg.L/2+margin,cfg.L/2-margin);
        end.z=THREE.MathUtils.clamp(end.z,-cfg.W/2+margin,cfg.W/2-margin);
        return end;
    }
    function staticTravel(dir,distance){const d=benchTravel(feet,dir,distance,benchBoxes());
        return door?.courtDoor?.travel(feet,dir,d)??d;}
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
        if(!player.loose||!cfg)return false;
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
        if(!door?.courtDoor?.clear||isBot()||exitPending)return;
        const {left,right}=door.userData.entrance;
        const point=door.worldToLocal(tmpDoor.copy(feet));
        if(Math.abs(point.z)<.78&&point.x>=left&&point.x<=right){
            exitPending=true;moveLeft=0;exit();
        }
    }
    let lastSlope=1,transferLock=0;
    const momentum=new THREE.Vector3();
    let shotQuality=null,passing=false;
    const movement=new THREE.Vector3(),desired=new THREE.Vector3();
    let botGoal=null,botSpeed=0,avoidSide=0,avoidTime=0;
    // Human controls and AI goals feed the same acceleration, braking and
    // gait controller. The AI supplies intent, not a velocity override.
    function moveWithIntent(motion,dir,dt,top){
        const fatigue=Math.max(0,runningTime-3-(getSkills()?.stamina??5)*.8);
        const alignment=motion.dot(dir);
        const targetSpeed=top/(1+.035*fatigue)*(alignment<0?.69:.79+.21*alignment);
        const braking=!motion.lengthSq()||movement.dot(motion)<0;
        desired.copy(motion).multiplyScalar(targetSpeed).sub(movement).clampLength(0,dt*(braking?22:14));
        movement.add(desired);
        if(movement.lengthSq()<.001){movement.setScalar(0);moveLeft=0;stoppedByContact=false;return;}
        if(stoppedByContact&&moveDirection.dot(motion)>.95){movement.setScalar(0);return;}
        stoppedByContact=false;
        if(held&&!athlete.gathering&&!athlete.passFake&&!athlete.receiving&&motion.lengthSq())toggleDribble();
        moveSpeed=movement.length();
        destination.copy(feet).addScaledVector(movement,1/moveSpeed);
        constrain(destination);moveDirection.subVectors(destination,feet);
        moveLeft=moveDirection.length();moveDirection.normalize();
    }
    function steerBot(dt){
        if(athlete.jumping)return;
        if(athlete.busy||athlete.feint||aim||contact.stagger){movement.setScalar(0);moveLeft=0;return;}
        const motion=botGoal?botGoal.clone().sub(feet):new THREE.Vector3();
        const distance=motion.length();
        if(distance<.03)motion.setScalar(0);else motion.normalize();
        if(motion.lengthSq()&&distance>.15){
            const obstacles=peers().filter(p=>p.id!==ballId&&p.visible);
            const clearance=.86;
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
                    return gap>=Math.min(clearance,d)-.002;
                });
            };
            const probe=Math.min(distance,1.20);
            const blocked=!clear(motion,probe);
            avoidTime=Math.max(0,avoidTime-dt);
            if(blocked){
                const side=avoidSide|| (ballId%2?1:-1);
                const choices=[.65,1.1,1.57,2.1,2.6].flatMap(a=>[a*side,-a*side]);
                if(avoidTime>0)choices.sort((a,b)=>Number(Math.sign(b)===side)-Number(Math.sign(a)===side));
                const route=choices.map(a=>({a,dir:motion.clone().applyAxisAngle(new THREE.Vector3(0,1,0),a)}))
                    .find(c=>clear(c.dir,Math.min(.65,probe)));
                if(route){motion.copy(route.dir);avoidSide=Math.sign(route.a);avoidTime=.7;}
                else motion.setScalar(0);
            }else if(!avoidTime)avoidSide=0;
        }else{avoidSide=0;avoidTime=0;}
        const dir=guardPoint?guardPoint.clone().sub(feet).setY(0).normalize():motion.clone();
        if(!dir.lengthSq())dir.set(Math.sin(athlete.heading),0,Math.cos(athlete.heading));
        // Slow within stopping distance, just as a human releases movement.
        const top=Math.min(botSpeed,Math.sqrt(2*22*distance));
        moveWithIntent(motion,dir,dt,top);
        if(botGoal&&moveLeft>distance&&movement.dot(motion)>0){destination.copy(botGoal);moveLeft=distance;}
    }

    let pendingShot=null,remoteAthlete=false,benchHeld=false,photoPose=null,openingKick=null,kickFollow=0,remoteRest=null;
    const texture=new THREE.TextureLoader().load(atlasUrl,request,undefined,()=>request());
    texture.colorSpace=THREE.SRGBColorSpace;
    texture.repeat.set(.25,.25);texture.offset.set(0,.75);
    texture.magFilter=THREE.LinearFilter;texture.minFilter=THREE.LinearFilter;
    texture.generateMipmaps=false;
    const sprite=new THREE.Sprite(new THREE.SpriteMaterial({map:texture,transparent:true,alphaTest:.02,depthTest:true,depthWrite:true,toneMapped:false}));
    sprite.scale.setScalar(R*2);if(ballId===3)sprite.material.color.set(0x9bffc8);group.add(sprite);
    // The rolling atlas has a fixed screen-space spin axis. A balanced
    // finger spin instead uses a real sphere rotating about world Y.
    function showFingerBall(){
        const striped=trainingIcon.includes('striped');
        if(!fingerBall){
            const canvas=document.createElement('canvas');canvas.width=512;canvas.height=256;
            const ctx=canvas.getContext('2d');
            const map=new THREE.CanvasTexture(canvas);map.colorSpace=THREE.SRGBColorSpace;
            const material=new THREE.MeshStandardMaterial({map,roughness:.82});
            fingerBall=new THREE.Mesh(new THREE.SphereGeometry(R,40,28),material);
            fingerBall.name='finger-spinning-ball';fingerBall.visible=false;group.add(fingerBall);
            fingerBall.userData.paint=value=>{
                ctx.fillStyle='#dd792b';ctx.fillRect(0,0,512,256);
                if(value){ctx.fillStyle='#202020';for(let i=0;i<8;i+=2)ctx.fillRect(i*64,0,64,256);}
                ctx.strokeStyle='#24211e';ctx.lineWidth=3.5;
                ctx.beginPath();
                for(let i=0;i<4;i++){ctx.moveTo(i*128,0);ctx.lineTo(i*128,256);}
                ctx.moveTo(0,128);ctx.lineTo(512,128);
                for(const phase of [0,Math.PI]){
                    for(let x=0;x<=512;x+=4){
                        const y=128+93*Math.sin(x/512*2*Math.PI+phase);
                        if(!x)ctx.moveTo(x,y);else ctx.lineTo(x,y);
                    }
                }
                ctx.stroke();map.needsUpdate=true;
            };
        }
        if(fingerBall.userData.striped!==striped){fingerBall.userData.paint(striped);fingerBall.userData.striped=striped;}
        fingerBall.position.copy(pos);fingerBall.rotation.set(0,spin*Math.PI*2,0);
        fingerBall.visible=true;sprite.visible=false;
    }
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
        if(!dribbling&&!held)return;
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
    hud.append(score,reset);stage.append(hud);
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
    let perch=null;
    const intent=new THREE.Vector3();
    function leaveBench(){
        if(!perch)return;
        feet.copy(perch.floor);athlete.setSurface(0);perch=null;releaseJump();
    }
    function vault(down){
        player.stop();
        if(dribbling){held=true;dribbling=false;}
        perch.down=down;perch.moving=true;
        athlete.jump(false,2.6);
        request();
    }
    function updateVault(){
        const {seat,floor,down}=perch;
        if(!perch.moving)return;
        // Transfer weight only after the shoes clear the front edge.
        const u=athlete.jumpProgress;
        const height=down?1-u:u;
        feet.lerpVectors(floor,seat.point,THREE.MathUtils.smoothstep(height,.25,.96));
        athlete.setSurface(seat.top*height);
        if(!athlete.jumping){
            perch.moving=false;
            if(down)leaveBench();
        }
    }
    function retrieve(){
        leaveBench();intent.setScalar(0);
        openingKick=null;kickFollow=0;remoteRest=null;
        alley=alleyTarget=retreat=null;
        if(seatState){seatState.onExit?.();seatState=null;}benchHeld=false;footPass=fingerSpin=false;
        passing=false;movement.setScalar(0);shotQuality=null;stoppedByContact=exitPending=blocked=false;runningTime=defenseAge=0;defenseFrame=-1;swipe=recovery=0;headingLock=null;drive=null;lastFinish=null;lastDunk=null;contact.reset();guardPoint=botGoal=null;botSpeed=0;defending=false;transferLock=idleTime=0;
        finishAttempt(false);resetSerial++;bankPlan=null;cancelAim();flying=false;dribbling=false;held=false;target.setAttribute('aria-label','Игрок. Потяните к мячу для подбора');moveLeft=0;pendingShot=null;remoteAthlete=false;if(cfg)athlete.reset(home,cfg);vel.set(0,0,0);pos.copy(home);elapsed=0;accumulator=0;spin=0;lastScore=-1;if(everTouched)scheduleHint();request();
    }
    reset.addEventListener('click',e=>{e?.stopPropagation();if(controllable){selectBall();retrieve();}});
    function rebuild(config,model){
        cfg=config;door=null;model.updateMatrixWorld(true);boxes=[];rings=[];
        const addCollider=(o,bounds)=>{boxes.push({kind:o.name,center:o.getWorldPosition(new THREE.Vector3()),bounds,inverse:o.matrixWorld.clone().invert(),rotation:new THREE.Matrix3().setFromMatrix4(o.matrixWorld),worldBounds:bounds.clone().applyMatrix4(o.matrixWorld).expandByScalar(R)});};
        model.traverse(o=>{
            if(o.userData.entrance){door=o;if(o.courtDoor)boxes.push(o.courtDoor.collider);}
            if(o.userData.ballFence){const {length,height,opening}=o.userData.ballFence;const piece=(l,r,b,t)=>{if(r>l&&t>b)addCollider(o,new THREE.Box3(new THREE.Vector3(l,b,-.035),new THREE.Vector3(r,t,.035)));};if(opening){piece(-length/2,opening.left,0,height);piece(opening.right,length/2,0,height);piece(opening.left,opening.right,opening.height,height);}else piece(-length/2,length/2,0,height);}
            if(o.userData.ballRim){
                const center=o.getWorldPosition(new THREE.Vector3());
                const inside=center.x<0?1:-1;
                const scoring={...o.userData.ballScoring??{
                    inside,freeThrowX:-inside*(config.L/2-Math.min(5.8,config.L*.42)),
                    keyHalfWidth:Math.min(4.9,config.W*.48)/2,
                    threePointRadius:Math.min(6.75,config.W*.44,config.L*(config.half?.82:.40))
                },zoneBoundary:Math.min(config.L/2-.035,(config.innerMarkingLength||18)/2)/3};
                rings.push({center,scoring});
            }
            if(!o.userData.ballCollider||!o.isMesh||o.geometry.type!=='BoxGeometry')return;
            o.geometry.computeBoundingBox();
            addCollider(o,o.geometry.boundingBox.clone());
        });
        // Start on the playing surface, slightly off centre.
        home.set(config.half?config.L*.14:0,R,([1,-1,0,1.7,-1.8,2.4,-1][ballId-1]??0)*Math.min(config.W*.13,2));
        retrieve();
    }
    let lastShot=null,bankPlan=null,attempt=null,nextScoop=false;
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
        lastFinish=null;drive=null;pendingShot=raw;
        athlete.startShot();
        request();
    }
    function closeShot(info){
        if(!canShoot())return;
        // Shorter players / higher hoops must not acquire impossible lift.
        if(info.kind===2&&dunkLiftFor(info.ring.center.y,athlete.height)>maxDunkLift){
            info={...info,kind:1,travel:Math.max(0,info.distance-1.24)};
        }
        passing=false;drive=info;lastFinish=info.kind===2?'dunk':'layup';
        moveLeft=0;held=true;dribbling=false;
        const dunk=info.kind===2;
        const variant=dunk?[-1,0,1][Math.floor(Math.random()*3)]:info.hand;
        const style=dunk?(info.distance<=2?'hop':'two-step'):(nextScoop?'scoop':'floater');
        if(!dunk)nextScoop=!nextScoop;
        info.style=style;
        lastDunk=dunk?{hand:variant,style}:null;
        athlete.face(info.dir);
        athlete.startShot(info.kind,false,info.ring.center.y,variant,style,-1,pos.clone(),info.travel,info.distance);
        pendingShot=info.dir.clone();
        request();
    }
    function activeRings(){const target=teamRim();return target?rings.filter(r=>r.center.distanceToSquared(target)<.01):rings;}
    function basket(dir=null){
        let best=null,rank=-Infinity;
        for(const entry of activeRings()){
            const to=entry.center.clone().sub(feet).setY(0);
            const score=dir?to.normalize().dot(dir):-to.lengthSq();
            if(score>rank){rank=score;best=entry;}
        }
        return best;
    }
    function pass(dir,strength=.5,distance=null,elevation=null,bounce=false,behind=false){
        alleyTarget=null;
        if(seatState||retreat||alley||!controllable||(!held&&!dribbling)||athlete.busy||aim)return;
        const speed=bounce&&distance!=null?THREE.MathUtils.clamp((distance-.42)/.76,3.8,12):passSpeed(strength);
        const time=distance==null ? .32+.54*strength : THREE.MathUtils.clamp((distance-.42)/speed,.15,1.25);
        athlete.face(dir);athlete.pushPass(behind);
        pos.copy(feet).addScaledVector(dir,behind?-.16:.42).setY(athlete.height*(behind?.54:.68)+athlete.lift);
        if(behind)pos.addScaledVector(new THREE.Vector3(dir.z,0,-dir.x),athlete.side*.47);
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
        receiveImpact(velocity,new THREE.Vector3());
    }
    function lobTo(receiver,plan){
        if(!player.carrying||player.locked||player.jumping||!receiver.prepareAlley(plan))return false;
        const dir=plan.target.clone().sub(feet).setY(0).normalize();
        athlete.face(dir);athlete.pushPass();
        pos.copy(feet).addScaledVector(dir,.42).setY(athlete.height*.68+athlete.lift);
        const velocity=plan.target.clone().sub(pos).divideScalar(plan.time);
        velocity.y+=.5*G*plan.time;
        passing=true;blocked=false;lastShot=null;pendingShot=drive=null;
        movement.setScalar(0);receiveImpact(velocity,new THREE.Vector3());
        alleyTarget=receiver.id;footPass=false;return true;
    }
    function shoot(dir,pitch,quality=null,strength=null){
        if(seatState||!canShoot()||!controllable||(!held&&!dribbling)||athlete.busy||aim)return;
        const ring=basket(dir);
        if(!ring)return;
        passing=false;movement.setScalar(0);shotQuality=quality;
        const finish=!athlete.jumping&&(dribbling||quality!==null)&&moveLeft>0&&moveSpeed>2.38&&runningFinish(feet,activeRings(),moveDirection,dir,55,120);
        if(finish){closeShot(finish);return;}
        athlete.face(dir);moveLeft=0;dribbling=false;held=true;lastFinish=null;
        const quick=athlete.jumping||quality!==null;
        athlete.startShot(0,quick);
        const origin=athlete.release();
        const to=ring.center.clone().sub(origin);
        const horizontal=Math.max(.2,to.dot(dir));
        // Elevation shapes the arc. A horizontal aiming error still misses the hoop.
        const time=THREE.MathUtils.clamp(.75+.068*horizontal+.24*pitch,.7,1.95);
        // The middle band reaches the hoop. Outside it the ball physically
        // falls short or travels long before the accuracy calculation.
        const power=strength==null?1:1+Math.min(0,strength-.44)*1.25+Math.max(0,strength-.56)*.82;
        pendingShot=dir.clone().multiplyScalar(horizontal*power/time);
        pendingShot.y=(to.y+.5*G*time*time)/time;
        if(quick)launch();
        request();
    }
    function launch(){
        const raw=pendingShot;pendingShot=null;blocked=false;footPass=false;
        pos.copy(athlete.release());
        shotOrigin.copy(drive?.from??feet);
        if(drive){
            const to=drive.ring.center.clone().sub(pos);
            if(drive.kind===2){
                // Release from the real animated grip above the rim. A blocked
                // approach does not teleport the ball to the cylinder.
                const drop=Math.max(0,-to.y),speed=3.8;
                const duration=Math.max(.045,(Math.sqrt(speed*speed+2*G*drop)-speed)/G);
                raw.copy(to).setY(0).divideScalar(duration).clampLength(0,1.1);
                raw.y=-speed;
            }
        }
        bankPlan=null;
        const skills=getSkills();
        const quality=shotQuality;shotQuality=null;
        let velocity;
        if(drive?.kind===2){
            // The ball is already above the hoop. Keep its downward velocity.
            const {center,scoring}=drive.ring;
            const index=rings.indexOf(drive.ring);
            if(index>=0&&pos.y>=center.y&&pos.y-center.y<.45&&pos.clone().setY(center.y).distanceTo(center)<.25)
                onHoopContact(index,9,'dunk',raw.clone());
            const profile=shotProfile(shotOrigin,center,scoring,cfg.L,skills,quality);
            const qualified=pos.y>center.y+.15&&!!intendedTarget(pos,raw,[drive.ring],G);
            const success=qualified&&(profile.probability==null||Math.random()<profile.probability);
            velocity=raw.clone();
            if(qualified&&!success)velocity.addScaledVector(new THREE.Vector3(drive.dir.z,0,-drive.dir.x),2.45);
            lastShot={...profile,qualified,success};
        }else if(drive?.kind===1){
            const flight=layupFlight(pos,drive);
            velocity=flight.velocity;raw.copy(velocity);bankPlan=flight.bank;
            lastShot={...shotProfile(shotOrigin,drive.ring.center,drive.ring.scoring,cfg.L,skills),
                qualified:true,style:drive.style,hand:drive.hand,target:drive.bank?'board':'rim',
                probability:.9,success:flight.success,roll:flight.roll};
        }else velocity=assistedVelocity(pos,raw,rings,cfg.L,skills,Math.random,G,result=>{lastShot=result;bankPlan=result.bank??null;},shotOrigin,quality);
        drive=null;
        onShot();const record=startAttempt(),profile=attemptProfile(pos,raw,rings,cfg.L,shotOrigin);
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
        if(teamBallMode()&&ballId===1&&!held&&!dribbling){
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
    function feint(kind){
        if(!controllable||athlete.busy||athlete.jumping||athlete.gathering||aim||athlete.feint||!kind)return false;
        if(held)toggleDribble();
        if(!dribbling)return false;
        const leg=moveLeft>0?lastSlope:-athlete.side;
        athlete.fake(Math.abs(kind)===2?2*leg:kind);
        idleTime=0;request();return true;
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
        nearest.begin(e);
    });
    function begin(e){
        if(seatState)return;
        if(!actorEnabled||!controllable||isRemoteControlled()||!cfg||aim||e.button!==0)return;
        if(isBot()){e.stopPropagation();e.preventDefault();menu();return;}
        if(closeView()||athlete.busy||orbit.enabled===false)return;
        e.preventDefault();e.stopPropagation();
        const selected=isSelected();touchBall();idleTime=0;guardPoint=null;defending=false;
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
                const finish=dribbling&&moveLeft>0&&moveSpeed>2.38&&
                    runningFinish(feet,activeRings(),moveDirection,groundDirection(dx,dy,camera),Math.hypot(dx,dy),performance.now()-gesture.started);
                if(finish)closeShot(finish);
                else move(dx,dy,gesture);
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
        moveSpeed=dribbleSpeed(screenDistance(destination.clone().project(camera)),maxVector,getSkills()?.speed);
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
    function collideBox(box){
        if(!box.worldBounds.containsPoint(pos))return;
        local.copy(pos).applyMatrix4(box.inverse);
        box.bounds.clampPoint(local,closest);
        normal.copy(local).sub(closest);
        let distance=normal.length();
        if(distance>=R)return;
        if(distance<1e-8){
            const b=box.bounds;
            const faces=[local.x-b.min.x,b.max.x-local.x,local.y-b.min.y,b.max.y-local.y,local.z-b.min.z,b.max.z-local.z];
            const index=faces.indexOf(Math.min(...faces));
            normal.set(0,0,0);normal.setComponent(Math.floor(index/2),index%2?1:-1);
            distance=-faces[index];
        } else normal.divideScalar(distance);
        normal.applyMatrix3(box.rotation).normalize();
        pos.addScaledVector(normal,R-distance+.0001);
        const impact=-vel.dot(normal),plan=bankPlan;
        if(plan&&box.kind==='backboard'&&Math.abs(box.center.x-plan.x)<.6&&normal.x*plan.inside>.9&&vel.dot(normal)<0){
            bankPlan=null;
            // Redirect only after an actual rebound from the front face.
            const time=.30;
            const targetZ=plan.z+(plan.success?0:plan.missSide*.60);
            vel.set((plan.x-pos.x)/time,(plan.y-pos.y+.5*G*time*time)/time,(targetZ-pos.z)/time);
            if(lastShot)lastShot.boardContact=true;
        }else{if(plan&&vel.dot(normal)<0)bankPlan=null;reflect(normal);}
        if(box.kind==='backboard'&&impact>.04){
            const index=rings.findIndex(r=>Math.abs(r.center.x-box.center.x)<.65);
            if(index>=0)onHoopContact(index,Math.min(16,impact)*.55,'board',vel.clone());
        }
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
            if(Math.hypot(x,z)<.23-.025-R){lastScore=index;const earned=pointsForShot(shotOrigin,ring.x,scoring);points+=earned;displayScore();finishAttempt(true,ring,scoring);onScore(index,vel.clone(),earned,lastFinish==='dunk'||lastFinish==='alley-oop'?'dunk':'shot');}
        }
    }
    function step(){
        prev.copy(pos);pos.addScaledVector(vel,STEP);pos.y-=.5*G*STEP*STEP;vel.y-=G*STEP;
        if(!blocked&&vel.y>0&&pos.y>1.3){
            for(const other of peers()){
                if(other.id===ballId||!other.visible||!other.blocking||pos.y>other.height+.9)continue;
                const hand=other.feet.clone().setY(pos.y);
                if(hand.distanceTo(pos)>.92)continue;
                blocked=true;bankPlan=null;vel.multiplyScalar(-.44);vel.y=-1.4;break;
            }
        }
        if(passing&&(!footPass||elapsed>.18)&&(!teamBallMode()||spareBall)&&catchBench(player,pos,vel)){
            finishAttempt(false);flying=passing=held=dribbling=false;benchHeld=true;footPass=false;vel.setScalar(0);hideHint();return;
        }
        if(passing&&alleyTarget){
            const other=peers().find(p=>p.id===alleyTarget);
            if(other?.visible&&canClaim(other.id)&&other.alleyReach(pos)&&
                (dualBalls()?other.ballAvailable:sharedBall()&&other.parked)){
                const point=pos.clone();
                finishAttempt(false);bankPlan=null;alleyTarget=null;
                if(dualBalls()){if(!player.exchangeFreeBall(other))return;}
                else player.park(true,true);
                other.finishAlley(point);return;
            }
        }
        // Hands can intercept the ball before the body capsule. Only the
        // local shared-ball simulation may transfer to another player slot.
        for(const other of peers()){
            if(!other.visible||!canReceive(other)||!other.local||other.locked||other.carrying||other.blocking||other.jumping&&!other.catching||
                (other.id===ballId?elapsed<.30||transferLock:spareBall?!other.parked&&!other.ballAvailable:dualBalls()?!other.ballAvailable:!sharedBall()||!other.parked))continue;
            if(other.catching&&pos.distanceToSquared(other.feet.clone().setY(other.height+other.lift))<4)
                other.trackCatch(pos);
            const rolling=other.ai&&pos.y<.45&&Math.abs(vel.y)<2&&vel.length()<5&&
                other.feet.distanceTo(pos.clone().setY(0))<.55;
            if(!rolling&&!catchInReach(pos,vel,other.feet,other.heading,other.height,other.lift,other.catching))continue;
            const point=pos.clone();
            if(dualBalls()&&other.id!==ballId&&!other.ballAvailable)continue;
            finishAttempt(false);bankPlan=null;alleyTarget=null;
            if(other.id===ballId){
                flying=passing=dribbling=false;footPass=false;held=true;vel.setScalar(0);if(!isBot()){moveLeft=0;movement.setScalar(0);}
                athlete.receiveCatch(point);hideHint();request();
            }else if(spareBall){
                if(!player.exchangeSpare(other))continue;
                other.catchBall(point);
            }else if(dualBalls()){
                if(!player.exchangeFreeBall(other))continue;
                other.catchBall(point);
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
            pos.addScaledVector(n,radius-distance+.001);reflect(n,.52);bankPlan=null;
        }
        for(const box of boxes)collideBox(box);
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
        const settled=pos.y<=R+.01&&vel.length()<.12;
        if(settled||elapsed>16){
            if(settled)pos.y=R;
            finishAttempt(false);alleyTarget=null;flying=false;footPass=false;vel.set(0,0,0);scheduleHint();
        }
        if(Math.abs(pos.x)>cfg.L/2+1.6||Math.abs(pos.z)>cfg.W/2+1.6||pos.y>Math.max(30,cfg.ceiling||0)+5)retrieve();
    }
    function update(dt,viewport,physicsOnly=false){
        if(ballId===1&&door?.courtDoor?.advance(dt,peers()))request();
        if(!cfg||disposed)return false;
        if(!visibleBall)return false;
        if(!physicsOnly&&aim?.traceDirty){aim.traceDirty=false;trace(aim.dx,aim.dy);}
        remoteSweep=null;
        if(!controllable){
            const sample=playback.advance(dt);
            playbackActive=!!sample?.active;
            if(sample){
                const {a,b,t}=sample;
                remoteAthlete=athlete.replay(a,b,t);
                remoteRest=a.rest? a.rest.map((n,i)=>THREE.MathUtils.lerp(n,b.rest?.[i]??n,t)):null;
                if(defenseFrame!==a.sequence){defenseFrame=a.sequence;defenseAge=0;}
                else defenseAge+=dt/1000;
                swipe=Math.max(0,Number(a.defense?.[1]||0)-defenseAge);
                if(ballId===1&&a.motion?.[15]!=null)door?.courtDoor?.setOpen(!!Number(a.motion[15]));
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
        if(controllable&&!actorEnabled)transferLock=Math.max(0,transferLock-dt/1000);
        if(controllable&&flying){
            accumulator+=Math.min(.15,dt/1000);
            while(accumulator>=STEP&&flying){accumulator-=STEP;step();}
        }
        if(controllable&&actorEnabled&&seatState){
            const seconds=Math.min(.1,dt/1000),state=seatState;
            athlete.walk(new THREE.Vector3(),0,seconds);athlete.tick(seconds);
            state.progress=THREE.MathUtils.clamp(state.progress+(state.stand?-1:1)*seconds/.58,0,1);
            const t=state.progress*state.progress*(3-2*state.progress);
            feet.copy(state.approach).lerp(state.seat.point,t);
            if(state.stand&&!state.progress){seatState=null;(state.done??state.onExit)?.();}
        }else if(controllable&&actorEnabled){
            const seconds=Math.min(.1,dt/1000);
            const picking=athlete.picking;
            transferLock=Math.max(0,transferLock-seconds);
            swipe=Math.max(0,swipe-seconds);recovery=Math.max(0,recovery-seconds);
            const beforeContact=feet.clone();
            if(!perch)contact.tick(seconds,cfg,held||dribbling,defending||swipe>0);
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
                    const length=(f(state.elapsed)-f(old))*1.12;
                    const dest=constrain(feet.clone().addScaledVector(state.back,length));
                    const travel=bodyTravel(state.back,feet.distanceTo(dest));
                    athlete.walk(state.back,travel,seconds);athlete.face(state.ring.center.clone().sub(feet));
                    if(state.elapsed>=.32){
                        state.phase='jump';athlete.jump(false,0);momentum.setScalar(0);
                    }
                }else if(athlete.lift>=.43||!athlete.jumping){
                    retreat=null;
                    const dir=state.ring.center.clone().sub(feet).setY(0).normalize();
                    shoot(dir,0,state.quality,.50);lastFinish='step-back';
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
                feet.addScaledVector(drive.dir,bodyTravel(drive.dir,advance));
            }
            if(athlete.jumping&&!perch){
                const travel=bodyTravel(momentum,moveSpeed*seconds*athlete.jumpMotion);
                constrain(feet.addScaledVector(momentum,travel));
            }

            athlete.tick(seconds);
            if(perch)updateVault();
            if(pendingShot&&!athlete.preparing)launch();
            if(alley?.started&&!athlete.preparing){if(!pendingShot&&!held)drive=null;alley=null;}

            if(picking&&!athlete.picking){
                passing=dribbling=false;held=true;dribbleTime=0;
                target.setAttribute('aria-label','Мяч в руках. Потяните игрока для броска, коснитесь для ведения');
            }
            if(isBot()&&!alley&&!retreat&&!openingKick){if(flying)athlete.resumeRun();steerBot(seconds);}
            const canWalk=!perch&&!athlete.jumping&&!aim&&!athlete.busy&&!contact.stagger&&!contact.waiting;
            let travel=canWalk?Math.min(moveLeft,moveSpeed*seconds):0;
            if(travel>0){
                moveDirection.subVectors(destination,feet).normalize();
                moveLeft=destination.distanceTo(feet);
                travel=Math.min(travel,moveLeft);
                const point=pickupTarget();
                if(point&&pickupReach(point)<.60)travel=athlete.stopAtBall(point,moveDirection,travel);
                const allowed=bodyTravel(moveDirection,travel,!defending&&!isBot());
                if(allowed<travel&&!contact.waiting){
                    moveLeft=0;
                    if(headingLock)stoppedByContact=true;
                }
                travel=allowed;
                moveLeft=Math.max(0,moveLeft-travel);
                spin+=dribbling?travel/(2*Math.PI*R):0;
            }
            athlete.walk(moveDirection,travel,seconds);
            runningTime=THREE.MathUtils.clamp(runningTime+(travel&&moveSpeed>3?seconds:-seconds*2),0,15);
            if(travel>0&&!defending&&!isBot())checkExit();
            if(headingLock&&!athlete.busy)athlete.orient(headingLock);
            if(guardPoint&&!athlete.busy)athlete.face(guardPoint.clone().sub(feet));
            idleTime=travel||athlete.feint||aim?0:idleTime+seconds;
            if(!benchHeld&&dualBalls()&&player.ballAvailable&&!athlete.busy&&!athlete.jumping&&!aim){
                const free=peers().filter(p=>p!==player&&p.loose&&p.ball.y<=R+.01&&canPickGround(p.ball))
                    .sort((a,b)=>a.ball.distanceToSquared(feet)-b.ball.distanceToSquared(feet))[0];
                if(free&&(flying||free.ball.distanceToSquared(feet)<pos.distanceToSquared(feet)))free.exchangeFreeBall(player);
            }
            if(teamBallMode()&&ballId===1&&!benchHeld&&!held&&!dribbling&&!athlete.busy&&!athlete.jumping&&!aim&&!spareBall){
                const free=peers().find(p=>p.spareBall&&p.loose&&canPickGround(p.ball));
                if(free&&(parked||!flying&&free.ball.distanceToSquared(feet)<pos.distanceToSquared(feet)))free.exchangeSpare(player);
            }
            if(!benchHeld&&(spareBall&&ballId===1||canClaim(ballId))&&!parked&&!athlete.jumping&&!athlete.busy&&!flying&&!held&&!dribbling&&!aim&&!transferLock&&pos.y<=R+.01&&canPickGround(pos)&&athlete.collect(pos,pickupReach(pos))){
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
        if(physicsOnly)return;
        if(photoPose){photoPose.time-=dt/1000;if(photoPose.time<=0||player.carrying||player.locked||player.jumping||moveLeft>.15)photoPose=null;}
        athlete.render(dt/1000,controllable&&isSelected(),dribbling,held,dribbleTime,actorEnabled&&(controllable||remoteAthlete),
            !controllable&&remoteRest?Object.fromEntries(['sit','hip','wallLean','phone','headYaw','phoneYaw','phonePitch','rest','scroll','talk','headDown'].map((key,i)=>[key,remoteRest[i]])):seatState?{sit:seatState.progress,hip:(seatState.seat.top+.10)/(athlete.height/1.85)}:openingKick||kickFollow?{standing:1,kick:openingKick?THREE.MathUtils.smoothstep(openingKick.time,.30,.55):kickFollow/.25,kickPoint:new THREE.Vector3(0,R,.5),ballProp:openingKick&&openingKick.time<.33?pos.clone().sub(feet).applyAxisAngle(new THREE.Vector3(0,1,0),-athlete.heading):null,ballKind:'ground-pickup',pickupBend:openingKick&&openingKick.time<.33?.32*Math.sin(Math.PI*openingKick.time/.33):0}:photoPose?{standing:1,expression:'smile',photoGesture:photoPose.gesture,photoGestureWeight:Math.min(1,photoPose.time*4),headYaw:photoPose.yaw}:null);
        loadingAvatar.hidden=!actorEnabled||!athlete.loading||!visibleBall||!controllable||isBot();
        if(!loadingAvatar.hidden){
            const url=portrait();
            if(url!==portraitUrl){portraitUrl=url;loadingImage.hidden=true;if(url)loadingImage.src=url;else loadingImage.removeAttribute('src');}
        }
        const frame=reduce?0:Math.floor(spin*16)%16;
        if(!parked)sprite.material.map.offset.set((frame%4)/4,(3-Math.floor(frame/4))/4);
        sprite.position.copy(pos);sprite.position.y=Math.max(R+.008,sprite.position.y);
        if(!parked&&benchHeld&&fingerSpin)showFingerBall();
        else{if(fingerBall)fingerBall.visible=false;sprite.visible=!parked;}
        shadow.position.set(pos.x,.009,pos.z);shadow.scale.setScalar(Math.max(.5,1-pos.y*.06));
        shadow.material.opacity=.23/(1+pos.y*.25);
        // Spectators see the pose but cannot control it.
        if(!controllable)return playbackActive||!!remote&&pos.distanceToSquared(remote.position)>.000001;
        const width=viewport?.width??stage.clientWidth,height=viewport?.height??stage.clientHeight;
        // A stable touch target spans the torso and feet even when the ball is elsewhere.
        projected.copy(feet).setY(.92).project(camera);
        const x=(projected.x+1)*width/2,y=(1-projected.y)*height/2;
        const scale=height*(camera.zoom||1)/(camera.top-camera.bottom);
        const hit=Math.max(40,.65*scale+16),targetHeight=Math.max(44,1.85*scale+12);
        target.style.width=hit+'px';target.style.height=targetHeight+'px';
        target.style.left=x+'px';target.style.top=y+'px';target.style.borderRadius='999px';
        const selected=isSelected();
        hud.style.borderColor=selected?accent:'transparent';
        hud.style.background=selected?accent+'33':'transparent';
        score.setAttribute('aria-pressed',String(selected));
        vector.style.left=x+'px';vector.style.top=y+'px';
        target.style.pointerEvents=athlete.busy?'none':'auto';target.tabIndex=athlete.busy||!actorEnabled?-1:0;
        target.hidden=isRemoteControlled()||!!seatState||!actorEnabled||!aim&&(Math.abs(projected.x)>1||Math.abs(projected.y)>1);
        if(closeView()||isBot()){
            hint.hidden=true;
            if(closeView())target.hidden=true;
            target.tabIndex=target.hidden?-1:0;
            if(isBot()){target.style.pointerEvents='auto';target.setAttribute('aria-label','Действия бота');}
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
        return !!seatState&&(seatState.stand||seatState.progress<1)||flying||actorEnabled&&(dribbling&&!aim||moveLeft>0||athlete.busy||athlete.moving||contact.stagger||transferLock>0||swipe>0||recovery>0);
    }
    function setMode(control,visible){
        if(!visible||!control)headingLock=null;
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
        remoteAthlete=athlete.replay(state);remoteRest=state.rest??null;swipe=Number(state.defense?.[1]||0);if(ballId===1&&state.motion?.[15]!=null)door?.courtDoor?.setOpen(!!Number(state.motion[15]));
        remotePush=state.motion?.slice(8,10).map(Number)??[0,0];dribbleTime=state.dribbleClock??0;remoteSeq=state.sequence;remote={position:new THREE.Vector3(...state.position),spin:state.spin};
        points=state.score;flying=state.flying;dribbling=state.dribbling;held=state.held;
        vel.fromArray(state.velocity);spin=state.spin;displayScore();request();
    }
    function resetLocal(clearScore=false){
        attempt=null;
        remote=null;remoteSeq=-1;playback.clear();playbackActive=false;clearRemoteContact();if(clearScore){points=0;displayScore();}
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
    function motionFrame(){
        const frame=[...athlete.motion(),...contact.impulse],meta=athlete.finishMotion();
        if(meta.length||athlete.surface||door)frame.push(...(meta.length?meta:[0,0,0,0]),athlete.surface,door?.courtDoor?.open?1:0);
        return frame;
    }
    function snapshot(){return {ballId,lift:Number(athlete.lift.toFixed(3)),quickRelease:athlete.quickRelease,gesture:athlete.gesture(),defense:[athlete.blocking,swipe].map(n=>Math.round(n*1000)/1000),motion:motionFrame(),athlete:athlete.snapshot(),position:pos.toArray(),velocity:vel.toArray(),flying,dribbling,held,spin,score:points,ring:lastScore<0?null:lastScore,resetSerial,dribbleClock:dribbleTime};}
    function dispose(){
        if(disposed)return;disposed=true;cancelAim();scene.remove(group);athlete.dispose();
        clearTimeout(hintTimer);hintMotion?.cancel();hint.remove();target.remove();vector.remove();hud.remove();loadingAvatar.remove();ballTarget.remove();texture.dispose();sprite.material.dispose();if(fingerBall){fingerBall.geometry.dispose();fingerBall.material.map.dispose();fingerBall.material.dispose();}
        shadow.geometry.dispose();shadow.material.dispose();guide.geometry.dispose();guide.material.dispose();aimRim.geometry.dispose();aimRim.material.dispose();
    }
    const player={
        id:ballId,feet,ball:pos,begin,
        hitDistance(e){
            if(!actorEnabled||!controllable||isRemoteControlled()||target.hidden||athlete.busy&&!isBot())return Infinity;
            const s=gestureStart(e);
            return Math.hypot(s.x-s.cx,s.y-s.cy);
        },
        get lift(){return athlete.lift;},
        get jumping(){return athlete.jumping;},
        get underBasket(){return rings.some(({center})=>Math.hypot(center.x-feet.x,center.z-feet.z)<=2.0);},
        get catching(){return athlete.catching&&this.underBasket;},
        trackCatch:athlete.trackCatch,
        get flightAge(){return elapsed;},
        get ballVelocity(){return vel;},
        catchBall(point){
            this.park(false);finishAttempt(false);bankPlan=null;flying=passing=dribbling=false;held=true;
            if(!isBot()){movement.setScalar(0);moveLeft=0;}vel.setScalar(0);idleTime=0;
            pos.copy(point);athlete.receiveCatch(point);hideHint();request();
        },
        gather(seconds){
            if(seconds>=0&&dribbling){held=true;dribbling=false;}
            athlete.gather(seconds);
        },
        jump(){
            if(!controllable||aim||athlete.busy||athlete.jumping||athlete.blocking||contact.stagger)return;
            if(perch){perch.floor=perch.exit;vault(true);return true;}
            if(!isBot()&&intent.lengthSq()&&headingLock&&intent.dot(headingLock)>.65){
                const seat=reserveJump(this,intent);
                if(seat){
                    const floor=constrain(seat.point.clone().addScaledVector(seat.inward,1.05));
                    const start=feet.clone();
                    perch={seat,floor:start,exit:floor};
                    vault(false);return true;
                }
            }
            const speed=moveLeft>0?moveSpeed:0;
            momentum.copy(moveDirection).multiplyScalar(speed>0?1:0);
            moveLeft=0;
            if(dribbling){held=true;dribbling=false;}
            athlete.jump(!this.carrying&&this.underBasket,speed);request();return true;
        },
        overheadMove(dir){
            if(!controllable||aim||athlete.busy||athlete.jumping||held)return;
            const d={left:[-24,0],right:[24,0],forward:[0,-24],back:[0,24]}[dir];
            if(d){touchBall();move(...d);}
        },
        shoot,pass,basket,feint,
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
        finishAtRim(dir,dunk){
            if(!canShoot()||!this.carrying||this.locked||athlete.jumping)return false;
            const info=runningFinish(feet,activeRings(),dir,dir,dunk?55:32,120);
            if(!info)return false;
            closeShot(info);return true;
        },
        get passing(){return passing&&flying;},
        get performingFeint(){return athlete.feint||athlete.passFake;},
        configure:athlete.configure,eyes:athlete.eyes,
        setNumber:athlete.setNumber,get number(){return athlete.number;},
        poseForPhoto(gesture,from){
            if(!isBot()||this.carrying||this.locked||this.jumping||moveLeft>.15)return;
            const delta=from.clone().sub(feet),yaw=Math.atan2(delta.x,delta.z)-athlete.heading;
            photoPose={gesture,time:2.1,yaw:THREE.MathUtils.clamp(Math.atan2(Math.sin(yaw),Math.cos(yaw)),-1.35,1.35)};
        },
        signalPass(value){
            if(!!value===athlete.callingPass)return;
            const all=peers();
            const source=all.find(p=>p.carrying&&!p.spareBall)
                ??all.find(p=>p.airborne&&!p.spareBall)
                ??all.find(p=>!p.parked&&!p.spareBall);
            athlete.signalPass(value,source?.ball);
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
            if(player.carrying||player.locked||player.jumping||!canShoot()||dunkLiftFor(plan.ring.center.y,athlete.height)>maxDunkLift)return false;
            alley={...plan,started:false};guardPoint=null;headingLock=null;return true;
        },
        alleyReach(point){
            if(!alley?.started||athlete.shotTime<.37||athlete.shotTime>.565||!drive)return false;
            const grip=new THREE.Vector3();athlete.carry(grip,false,0);
            return point.distanceTo(grip)<.36;
        },
        finishAlley(point){
            if(!alley?.started||!drive)return;
            player.park(false);flying=passing=dribbling=false;held=true;vel.setScalar(0);pos.copy(point);
            pendingShot=drive.dir.clone();lastFinish='alley-oop';shotQuality=null;hideHint();request();
        },

        revealForPhoto:athlete.revealForPhoto,
        nudgeAside(dir,distance){
            if(perch||seatState||alley||!actorEnabled||!controllable||athlete.jumping||athlete.busy)return false;
            const before=feet.clone();
            constrain(feet.addScaledVector(dir,staticTravel(dir,distance)));
            if(moveLeft>0){moveDirection.subVectors(destination,feet);moveLeft=moveDirection.length();moveDirection.normalize();}
            request();return before.distanceToSquared(feet)>1e-8;
        },
        get seated(){return !!seatState;},get onBench(){return !!perch;},
        get seatDrop(){return seatState?Math.max(0,1.011*athlete.height/1.85-seatState.seat.top-.10)*seatState.progress:0;},
        sitOn(seat,onExit){
            if(perch||seatState||!actorEnabled||!controllable||this.carrying||this.locked||athlete.jumping)return false;
            this.stop();athlete.orient(seat.inward);athlete.drop();
            const approach=seat.point.clone().addScaledVector(seat.inward,.66);
            seatState={seat,onExit,approach:feet.clone(),progress:0,stand:false,exit:constrain(approach)};
            request();return true;
        },
        standUp(done){
            if(!seatState||seatState.stand)return false;
            seatState.approach.copy(seatState.exit);seatState.stand=true;seatState.done=done;request();return true;
        },
        cancelSeat(){leaveBench();seatState?.onExit?.();seatState=null;},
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
        get runningVelocity(){return moveLeft>0?moveDirection.clone().multiplyScalar(moveSpeed):new THREE.Vector3();},
        setActor(value){if(actorEnabled!==value){actorEnabled=value;if(!value){athlete.dispose();moveLeft=0;movement.setScalar(0);}}},
        get ballAvailable(){return !benchHeld&&visibleBall&&!parked&&!held&&!dribbling&&!athlete.picking&&!pendingShot;},
        get hasActor(){return actorEnabled;},
        get sceneVisible(){return visibleBall;},
        get seatPose(){return seatState?[seatState.progress,(seatState.seat.top+.10)/(athlete.height/1.85),0,0,0,0,0,0,0,0,0]:null;},get striped(){return sprite.material.map===peers()[1]?.map||sprite.material.map===peers()[6]?.map;},
        goToBall(point){if(!actorEnabled||!controllable||athlete.busy||this.carrying)return;destination.copy(approachForBall(point)??point).setY(0);constrain(destination);moveDirection.subVectors(destination,feet);moveLeft=moveDirection.length();moveDirection.normalize();moveSpeed=3.25;request();},
        canPickGround,approachForBall,recoverGround,
        get spareBall(){return spareBall;},
        setSpare(value){spareBall=value;},
        freeState(){return {spareBall,footPass,point:pos.clone(),velocity:vel.clone(),origin:shotOrigin.clone(),flying,passing,elapsed,accumulator,spin,lastScore,bankPlan,attempt,lastShot,blocked,map:trainingMap,icon:trainingIcon};},
        setFreeState(state){
            pos.copy(state.point);vel.copy(state.velocity);shotOrigin.copy(state.origin);
            ({flying,passing,elapsed,accumulator,spin,lastScore,bankPlan,attempt,lastShot,blocked,spareBall=false,footPass=false}=state);
            trainingMap=sprite.material.map=state.map;trainingIcon=ballIcon.style.backgroundImage=state.icon;
            sprite.position.copy(pos);sprite.position.y=Math.max(R+.008,sprite.position.y);scheduleHint();
        },
        exchangeSpare(other){
            if(!teamBallMode()||this.benchHolding||other.benchHolding||this.carrying||other.carrying||!this.spareBall&&!other.spareBall||!this.spareBall&&!this.parked&&this.airborne||!other.spareBall&&!other.parked&&other.airborne)return false;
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
            if(!dualBalls()||!this.ballAvailable||!other.ballAvailable)return false;
            const source=this.freeState(),destination=other.freeState();
            this.setFreeState(destination);other.setFreeState(source);return true;
        },
        resetTrainingMap(){trainingMap=sprite.material.map=texture;trainingIcon=ballIcon.style.backgroundImage='url("'+atlasUrl+'")';},
        shareMap(from){
            const map=from?.map??(dualBalls()||teamBallMode()&&(ballId===1||ballId===7)?trainingMap:texture);
            if(sprite.material.map!==map){sprite.material.map=map;ballIcon.style.backgroundImage=from?'url("'+defaultAtlas+'")':(dualBalls()||teamBallMode()&&(ballId===1||ballId===7))?trainingIcon:'url("'+atlasUrl+'")';}
        },
        get map(){return texture;},
        get height(){return athlete.height;},
        get shotTime(){return athlete.shotTime;},
        get preparing(){return athlete.preparing;},
        get blocking(){return athlete.blocking>(controllable?0:defenseAge);},
        get stealing(){return swipe>0;},
        get airborne(){return flying;},
        get handling(){return getSkills()?.handling??5;},
        get reachRadius(){return 1.15+.05*(getSkills()?.defense??5);},
        block(){if(recovery||!this.jump())return;athlete.block();recovery=1.14-.04*(getSkills()?.defense??5);},
        reach(){if(recovery||athlete.busy)return false;swipe=.36;recovery=.86;return true;},
        stop(){intent.setScalar(0);movement.setScalar(0);cancelAim();headingLock=null;moveLeft=0;stoppedByContact=false;},
        steer(motion,dir,dt,walk){
            if(seatState||alley||retreat||!cfg||!controllable||aim)return;
            headingLock=dir;
            intent.copy(motion);
            if(athlete.jumping)return;
            if(perch){
                if(!athlete.busy&&motion.dot(perch.seat.inward)>.35){perch.floor=perch.exit;vault(true);}
                return;
            }
            if(athlete.busy||contact.stagger){movement.setScalar(0);return;}
            moveWithIntent(motion,dir,dt,walk?1.65:3.7+.17*(getSkills()?.speed??5));
        },
        get recovering(){return contact.recovering;},
        get local(){return controllable;},
        get ai(){return isBot();},
        get visible(){return actorEnabled&&visibleBall&&(controllable||remoteAthlete);},
        get heading(){return athlete.heading;},get side(){return athlete.side;},
        get nearDoor(){return !this.carrying&&!seatState&&!perch&&!athlete.busy&&!!door?.courtDoor?.near(feet);},
        toggleDoor(){if(this.nearDoor){door.courtDoor.setOpen(!door.courtDoor.open);request();}},
        get carrying(){return !parked&&(dribbling||held);},
        get impulse(){return controllable?contact.impulse:remotePush;},
        get parked(){return parked;},
        get locked(){return !!openingKick|| !!seatState||!!alley||!!retreat||!!aim||athlete.busy||contact.stagger;},
        get idle(){return idleTime>.15&&!athlete.feint&&!moveLeft;},
        get loose(){return !benchHeld&&visibleBall&&!parked&&!flying&&!held&&!dribbling&&!athlete.picking&&!transferLock;},
        yieldTo(dir,bounds){if(!this.locked){moveLeft=0;contact.recoil(dir,bounds);}},
        guard(goal,point,speed=3.55,defense=false){
            botGoal=goal?constrain(goal.clone().setY(0)):null;
            botSpeed=goal?speed:0;guardPoint=goal?point:null;defending=!!goal&&defense;
        },
        park(value,preservePose=false){
            if(value&&!parked){
                openingKick=null;kickFollow=0;
                alley=alleyTarget=retreat=null;benchHeld=false;footPass=fingerSpin=false;passing=false;movement.setScalar(0);cancelAim();finishAttempt(false);flying=held=dribbling=false;pendingShot=drive=null;
                if(!preservePose)athlete.drop();moveLeft=0;vel.set(0,0,0);hideHint();
            }
            parked=value;sprite.visible=shadow.visible=!value;
            reset.disabled=value||!controllable||isBot();
        },
        restore(){this.park(false);retrieve();},
        take(point,controlled){
            this.park(false);moveLeft=0;vel.set(0,0,0);idleTime=0;
            if(controlled){held=true;dribbling=false;athlete.carry(pos,false,0);}
            else pos.copy(point);
        },
        knock(impulse){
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
    return {player,hud,select:selectBall,rebuild,update,dispose,setMode,setPlaybackDelay:playback.setDelay,applyRemote,applyRemoteBatch,resetLocal,snapshot,collisionBody,stationaryBody,remoteSweep:()=>remoteSweep,consumeRemoteImpact,receiveImpact,score:()=>points,active:()=>visibleBall&&(!!alley||!!retreat||!!seatState&&(seatState.stand||seatState.progress<1)||playbackActive||flying||actorEnabled&&(athlete.jumping||!!aim||dribbling||moveLeft>0||athlete.busy)),aiming:()=>!!aim,touched:()=>everTouched,
        inspect:()=>({ballId,visible:visibleBall,controllable,blocked,height:athlete.height,actorEnabled,atlas:trainingIcon,parked,defending,lastFinish,lastDunk,motion:athlete.motion(),athlete:athlete.snapshot(),held,selected:isSelected(),position:pos.toArray(),velocity:vel.toArray(),flying,aiming:!!aim,dribbling,touched:everTouched,moveLeft,moveSpeed,lastShot,aimTarget:aimRim.visible?aimRim.position.toArray():null,score:points,colliders:boxes.length,rings:rings.length})};
}

export function createCourtBalls(options) {
    const aiming=new Set();let selected=-1,panel=null,controller=null,gameState=null;
    const hostedMembers=new Map(),remoteCommands=new Map();let guestProxy=null,guestProxyId=null;
    let pendingCross=null,view=null,controlled=null;
    const exit=()=>options.root?.closest('dialog[open]')?.close();
    const clearSelection=()=>{
        if(aiming.size)return;
        selected=-1;options.request();
    };
    const surface=options.orbit.domElement;
    function outside(e){
        if(view?.mode)return;
        pendingCross=null;
        const test=balls[selected]?.player.startCross(e);
        if(test)pendingCross={test,index:selected,id:e.pointerId,view:options.camera.position.clone()};
        clearSelection();
    }
    function endCross(e){
        const saved=pendingCross;pendingCross=null;
        if(saved&&saved.id===e.pointerId&&saved.test(e)){
            selected=saved.index;
            options.camera.position.copy(saved.view);options.orbit.update?.();options.request();
        }
    }
    surface?.addEventListener('pointerdown',outside,true);
    surface?.addEventListener('pointerup',endCross,true);
    const atlases=[defaultAtlas,'/images/court-ball-striped-16.webp'];if(options.courtId)atlases.push(defaultAtlas,defaultAtlas,defaultAtlas,defaultAtlas,'/images/court-ball-striped-16.webp');
    const balls=atlases.map((atlasUrl,index)=>
        createCourtBall({...options,peers:()=>players,teamRim:()=>duel.teamRim??(gameState?.match?.rim?new THREE.Vector3(...gameState.match.rim):null),sharedBall:()=>!!duel.mode&&duel.mode!=='partner',dualBalls:()=>!gameState&&(!duel.mode||duel.mode==='partner'),canShoot:()=>index!==6&&duel.canShoot(index+1),canClaim:id=>id!==7&&duel.canClaim(id),teamBallMode:()=>!gameState&&duel.mode==='team',catchBench:(player,point,velocity)=>!gameState&&!duel.checking&&bench.receive(player,point,velocity),benchBoxes:()=>bench.collisionBoxes(),
            reserveJump:(p,dir)=>p===controlled?bench.reserveJump(p,dir):null,
            releaseJump:()=>bench.releaseSeat(),portrait:()=>appearance?.loadingPortrait||local?.avatar||appearance?.image,portraitFallback:()=>local?.avatar||appearance?.image,pickBall:p=>(controlled??players[0])?.goToBall(p.ball),atlasUrl,ballId:index+1,exit,
            onShot:()=>{if(!players[index]?.spareBall)duel.openingShot(index+1);},
            onScore:(ring,vel,earned,kind)=>{if(!players[index]?.spareBall)duel.recordScore(index+1,earned);options.onScore?.(ring,vel,earned,kind);},
            closeView:()=>view?.mode,isBot:()=>duel.isBot(index+1),isRemoteControlled:()=>hostedMembers.has(index+1),menu:()=>controller?.botMenu(),
            getSkills:()=>duel.isBot(index+1)||hostedMembers.has(index+1)?duel.skillsFor(index+1):panel?.skills(index)??null,
            startAttempt:()=>duel.isBot(index+1)||hostedMembers.has(index+1)?null:panel?.shotRecorder(index),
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
    const bench=createCourtBench(options.scene,options.request);
    let benchKey="",temporaryRest=null,restStarted=false;
    const local=options.players?.[0];
    let appearance=local?.appearance;
    const updates=new AbortController();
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
            if(data.appearance.image===local.appearance.image&&data.appearance.generationId===local.appearance.generationId&&data.appearance.loadingPortrait===local.appearance.loadingPortrait)return;
            local.appearance=appearance=data.appearance;
            controlled?.configure(local.build,appearance);

            if(duel.mode==='team'){modeKey=null;setLive(null);}
            panel?.resetKit();
            options.request();
        }catch{ /* Keep the current player when the owner session is unavailable. */ }
    }
    if(appearance&&options.courtId){
        window.addEventListener('storage',e=>{
            if(e.key==='mskba:primary-avatar-changed')refreshAppearance();
        },{signal:updates.signal});
        window.addEventListener('pageshow',e=>{if(e.persisted)refreshAppearance();},{signal:updates.signal});
        window.addEventListener('focus',refreshAppearance,{signal:updates.signal});
    }
    if(local)panel=createCourtPlayerPanel(options.stage,options.players,balls,options.request,options.courtId,kit=>{
        if(!controlled)return;
        appearance={...local.appearance,kit};
        controlled.configure(local.build,appearance);

        if(duel.mode==='team'){modeKey=null;setLive(null);}
        options.request();
    });
    const botStyles=new Map();
    function botAppearance(config,current){
        const same=config.team==='own'&&config.uniform==='same';
        const source=same?current:null;
        const key=JSON.stringify([config.uniform,config.number,source?.kit,source?.image,source?.uniform_kit]);
        const cached=botStyles.get(config.id);
        if(cached?.key===key)return cached.style;
        const style=same?{uniform_kit:source?.uniform_kit||'street_black',kit:source?.kit,uniformImage:!source?.kit?source?.image:null,gameNumber:config.number}:
            {uniform_kit:config.uniform};
        botStyles.set(config.id,{key,style});return style;
    }
    let modeKey=null;
    function botBuild(config){
        return config?{height:config.height/185,width:THREE.MathUtils.clamp(Math.sqrt(config.weight/80)*({slim:.94,athletic:1.04,stocky:1.08}[config.body]??1),.7,1.45)}:null;
    }
    function sendToBench(p){
        const config=duel.roster.find(c=>c.id===p.id);
        bench.send(p,botBuild(config),config?botAppearance(config,appearance):null,{mode:duel.mode,level:duel.level,teamConfig:config,teamSize:duel.teamSize,name:duel.nameFor(p.id)});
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
    const bot=(mode,level)=>{
        if(gameState||!controlled||hostedMembers.size&&mode!=='team-start')return false;
        const previousMode=duel.mode;
        if(mode==='team-random'){
            if(!duel.randomRoster())return false;
            for(const config of duel.roster)bench.remove(config.id);
            setLive(null);controller?.benchChanged();return true;
        }
        if(mode==='team-start'){
            if(duel.startMatch()){controller?.benchChanged();options.request();}
            return duel.opening!==null;
        }
        if(mode==='bot-name'){const name=duel.setName(level.id,level.name);if(name){bench.setName(level.id,name);controller?.benchChanged();}return !!name;}
        if(mode==='number'){
            const result=duel.setNumber(1,level);
            if(result){controller?.benchChanged();options.request();}
            return !!result;
        }
        if(mode==='bench-pass'){
            const point=bench.target(level);
            if(!point||!controlled.carrying||duel.checking)return;
            const delta=point.clone().sub(controlled.feet).setY(0),distance=delta.length();
            if(distance>.65)controlled.pass(delta.normalize(),THREE.MathUtils.clamp((distance/1.05-5.5)/10,.48,1),distance);
            return;
        }
        if(mode==='bench-return'){
            if(temporaryRest?.id===level){returnRestingBot();return;}
            const saved=bench.roster.find(a=>a.id===level);
            if(!saved||saved.returning)return;
            const config=saved.config;
            if(duel.mode&&duel.mode!==config.mode)return;
            bench.returnPlayer(level,(point,heading)=>{
                if(duel.mode&&duel.mode!==config.mode)return false;
                if(config.mode==='team'){
                    if(duel.mode!=='team'){duel.configure('team');duel.setTeamSize(config.teamSize??2);balls[0].resetLocal(true);players[0].park(false);}
                    if(!duel.addBot(config.teamConfig))return false;
                }else duel.configure(config.mode,config.level);
                setLive(null);
                const player=players[level-1];player.feet.copy(point);
                player.guard(point,point.clone().add(new THREE.Vector3(Math.sin(heading),0,Math.cos(heading))),0);
                controller?.benchChanged();options.request();return true;
            });
            controller?.benchChanged();options.request();return;
        }
        if(mode==='team-add'){
            if(!duel.addBot(level))return false;
            const id=level.id??duel.roster.filter(c=>c.team===level.team).at(-1)?.id;
            bench.remove(id);
        }else if(mode==='team-remove'){
            if(temporaryRest?.id===level){bench.remove(level);temporaryRest=null;duel.removeBot(level);setLive(null);controller?.benchChanged();return;}
            const p=players[level-1];if(duel.roster.some(c=>c.id===level))sendToBench(p);
            duel.removeBot(level);
        }else{
            if(!mode&&previousMode)duel.activeBots().forEach(sendToBench);
            if(temporaryRest&&mode!==previousMode){bench.remove(temporaryRest.id);temporaryRest=null;restStarted=false;}
            const starting=mode==='team'&&previousMode!=='team';
            duel.configure(mode,level);
            if(starting)duel.setTeamSize(level===3?3:2);
            if(starting){balls[0].resetLocal(true);players[0].park(false);}
            if(mode&&mode!=='partner'&&previousMode==='partner'){balls[0].resetLocal(false);players[0].park(false);players[1].park(true);}
            if(mode&&mode!=='team')bench.remove(2);
            if(previousMode&&!mode){players[1].park(false);balls[1].resetLocal(false);}
        }
        setLive(null);controller?.benchChanged();return true;
    };
    function action(type,dir,pitch,quality,strength){
        if(!controlled)return;
        if(gameState?.remoteControl){
            controller?.guestAction(type,dir,pitch,quality,strength);return;
        }
        performAction(controlled,type,dir,pitch,quality,strength);
    }
    function performAction(actor,type,dir,pitch,quality,strength){
        if(!actor)return;
        if(type==='seat'){
            if(gameState||actor!==players[0])return;
            if(actor.seated)actor.standUp(()=>bench.releaseSeat());
            else{
                const seat=bench.reserveSeat(actor);
                if(seat&&!actor.sitOn(seat,()=>bench.releaseSeat()))bench.releaseSeat();
            }
            return;
        }
        if(actor.seated)return;
        if(type==='defend'&&actor.nearDoor){actor.toggleDoor();return;}
        if(type==='requestPass'){
            actor.signalPass(!!quality&&!actor.carrying);
            if(!gameState)duel.requestPass(!!quality,actor);
            return;
        }
        if(type==='jump'){actor.jump();return;}
        if(type==='fakePass'){actor.fakePass(quality===1?1:-1);return;}
        if(type==='feint'){if([1,-1,2,-2,3,-3,4,-4].includes(quality))actor.feint(quality);return;}
        if(type==='stepBack'){if(dir?.lengthSq())actor.stepBack(dir,quality==null?null:THREE.MathUtils.clamp(quality,0,1));return;}
        if(type==='shot'){if(dir?.lengthSq())actor.shoot(dir,pitch??0,quality==null?null:THREE.MathUtils.clamp(quality,0,1),strength);return;}
        if(type==='pass'||type==='behindPass'){
            if(!dir?.lengthSq())return;
            const behind=type==='behindPass';
            if(actor.spareBall)actor.pass(dir,strength,null,pitch,false,behind);
            else if(duel.checking)duel.sendCheck(actor);
            else if(!behind&&!gameState&&pitch==null&&duel.tryLob(actor,dir)){}
            else actor.pass(dir,strength,null,pitch,false,behind);
            return;
        }
        if(duel.mode==='partner')return;
        if(type==='defend'){
            const rivals=players.filter(p=>p!==actor&&p.visible&&(duel.mode!=='team'||duel.teamOf(p)!==duel.teamOf(actor))&&(p.carrying||p.airborne||p.preparing));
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
    let trainingActive=false,spareMode=false;
    function setLive(state){
        const previous=gameState;gameState=state;
        const wasTraining=trainingActive;
        const expanded=options.root?.classList.contains('is-expanded')&&location.hash==='#game';
        const own=state?.ownBall;
        if(duel.mode&&(state||!expanded))duel.configure(null);
        if(state||!expanded){controlled?.cancelSeat();bench.clear();temporaryRest=null;restStarted=false;}
        bench.setLocal(expanded&&!state);
        const key=JSON.stringify([expanded,state?.id,own,state?.remoteControl,state?.hosted,state?.capacity,state?.players.map(p=>[p.ballId,p.membership,p.build,p.actor,p.parked,p.striped,p.number]),duel.mode,duel.teamSize,duel.roster]);
        if(key===modeKey)return;modeKey=key;
        trainingActive=!!expanded&&!state&&(!duel.mode||duel.mode==='partner');
        if(trainingActive&&!wasTraining){
            for(const b of balls.slice(0,2)){b.player.park(false);b.resetLocal(false);b.player.resetTrainingMap();}
        }
        const nextSpare=!!expanded&&!state&&duel.mode==='team';
        if(nextSpare!==spareMode){
            players[0].setSpare(false);players[0].resetTrainingMap();
            const extra=balls[6];
            if(extra){extra.player.park(!nextSpare);extra.resetLocal(false);extra.player.setSpare(nextSpare);extra.player.resetTrainingMap();}
            spareMode=nextSpare;
        }
        selected=-1;pendingCross=null;
        controlled=expanded?(state?.remoteControl?remoteViewPlayer(state.remoteControl):state?players[own-1]:players[0]):null;
        if(!state?.remoteControl)remoteViewPlayer(null);
        if(controlled&&local?.appearance&&!previous&&!state)refreshAppearance();
        view?.assign(controlled,!!state?.remoteControl);
        players.forEach(p=>p.shareMap((duel.isBot(p.id)||hostedMembers.has(p.id))&&duel.mode!=='partner'?players[0]:null));
        balls.forEach((ball,index)=>{
            const id=index+1,member=state?.players.find(p=>p.ballId===id);
            const visible=state?!!member:expanded&&(index===0||trainingActive&&index===1||spareMode&&id===7||duel.isBot(id)||hostedMembers.has(id));
            const control=visible&&expanded&&(!state||own===id);
            if(!state&&(previous||!expanded))ball.resetLocal(!!previous);
            const actor=index!==6&&(state?!!member&&(member.actor??true):index===0||(duel.isBot(id)||hostedMembers.has(id))&&!duel.isResting(id));
            const owner=(control&&!state&&index===0)||member?.own;
            const config=duel.mode==='team'?duel.roster.find(p=>p.id===id):null;
            const build=config?botBuild(config):owner?local?.build:member?.build;
            const look=config?botAppearance(config,appearance):owner?appearance:null;
            ball.player.setActor(actor);ball.player.configure(build,look);ball.setPlaybackDelay(state?.hosted?180:420);
            if(actor&&!state)ball.player.setNumber(duel.numberFor(id));
            if(state?.activity&&member){
                ball.player.park(!!member.parked,true);
                ball.player.shareMap(players[member.striped?1:0]);
                if(actor)ball.player.setNumber(member.number);
            }else if(visible&&(state||!duel.mode||duel.mode==='partner'))ball.player.park(false);
            ball.setMode(control,visible);
        });
        panel?.setLive(state,expanded);
    }
    if(options.courtId){
        view=createCourtView(options,action,()=>duel.activeBots().sort((a,b)=>a.feet.distanceToSquared(controlled?.feet??players[0].feet)-b.feet.distanceToSquared(controlled?.feet??players[0].feet))[0]??null,()=>controller?.botMenu(),players);
        controller=createCourtLive({...options,bot,duel,viewer:options.players?.[0]??null,balls,setLive,photos:()=>bench.photos,benchRoster:()=>bench.roster,benchCanPass:()=>!!controlled?.carrying&&!duel.checking,restingFrames:()=>bench.frames(),setHosted,receiveControl});
        setLive(null);
    }

    const contactNormal=new THREE.Vector3();
    function collideBalls(){
        let changed=false;
        const bodies=balls.map(ball=>ball.collisionBody());
        for(let i=0;i<balls.length;i++)for(let j=i+1;j<balls.length;j++){
            const a=bodies[i],b=bodies[j];
            if(!a||!b||!a.moving&&!b.moving)continue;
            contactNormal.copy(b.position).sub(a.position);
            const distance=contactNormal.length();
            if(distance>=2*R)continue;
            if(distance<1e-8)contactNormal.set(1,0,0);else contactNormal.divideScalar(distance);
            const overlap=(2*R-distance+.0002)/2;
            a.position.addScaledVector(contactNormal,-overlap);b.position.addScaledVector(contactNormal,overlap);
            a.position.y=Math.max(R,a.position.y);b.position.y=Math.max(R,b.position.y);
            const approaching=(a.velocity.dot(contactNormal)-b.velocity.dot(contactNormal));
            if(approaching>0){
                const impulse=approaching*(1+.78)/2;
                balls[i].receiveImpact(contactNormal.clone().multiplyScalar(-impulse),a.velocity);
                balls[j].receiveImpact(contactNormal.clone().multiplyScalar(impulse),b.velocity);
                bodies[i]=balls[i].collisionBody();bodies[j]=balls[j].collisionBody();
            }
            changed=true;
        }
        return changed;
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
        rebuild:(...args)=>{controlled?.cancelSeat();balls.forEach(ball=>ball.rebuild(...args));bench.rebuild(...args);view?.rebuild(args[0]);},
        get perspective(){return !!view?.mode;},
        camera:(width,height)=>view?.frame(width,height),
        update:(dt,viewport)=>{
            const seconds=Math.min(.1,dt/1000);
            let active=view?.tick(seconds,!!gameState?.remoteControl||!!duel.mode&&duel.mode!=='partner'&&players.some(p=>p!==controlled&&p.visible&&(duel.mode!=='team'||duel.teamOf(p)!=='own')&&(p.carrying||p.airborne)),!!gameState?.remoteControl||!gameState&&duel.canRequestPass,!gameState&&controlled?(controlled.seated?'stand':bench.nearSeat(controlled)?'sit':null):null)||false;
            if(spareMode&&controlled?.spareBall&&!controlled.benchHolding&&!controlled.carrying&&!controlled.locked&&!controlled.jumping){
                const extra=players[6];
                if(extra&&!controlled.parked)controlled.exchangeSpare(extra);
            }
            if(hostedMembers.size&&applyRemoteControls(seconds))active=true;
            updateTemporaryRest(seconds);
            if((!bench.hasBall||duel.mode==='team')&&(!controlled?.seated||duel.mode==='partner'||duel.mode==='team'&&duel.activeBots().some(p=>duel.teamOf(p)==='own'))&&duel.update(seconds))active=true;
            if(bench.update(seconds,controlled?.feet??players[0].feet,players,p=>!gameState&&(!duel.mode||duel.mode==='partner'||p.spareBall),id=>id===1?(options.players?.[0]?.name||'Игрок'):duel.nameFor(id)))active=true;
            const key=JSON.stringify([bench.roster.map(a=>[a.id,a.returning,a.seated,a.standing,a.holding]),!!controlled?.carrying,duel.checking,duel.started,duel.opening]);
            if(key!==benchKey){benchKey=key;controller?.benchChanged();}
            const own=gameState?.ownBall?balls[gameState.ownBall-1]:null;
            const before=own?.stationaryBody();
            // Keep the two locally owned bodies on the same small physics
            // timestep; render their DOM/WebGL overlays only once per frame.
            if(!gameState&&dt>0&&balls.filter(ball=>ball.collisionBody()).length>=2&&balls.some(ball=>ball.collisionBody()?.moving)){
                let remaining=Math.min(150,dt);
                while(remaining>1e-6){
                    const slice=Math.min(1000/240,remaining);
                    for(const ball of balls)ball.update(slice,viewport,true);
                    collideBalls();remaining-=slice;
                }
                for(const ball of balls)if(ball.update(0,viewport))active=true;
            }else for(const ball of balls)if(ball.update(dt,viewport))active=true;
            if(own&&collideOnline(own,before)){own.update(0,viewport);active=true;}
            if(bench.takePhoto(options.phonePhoto,players))controller?.photosChanged();
            view?.score(balls,gameState?.remoteControl?{mode:'team',teamScore:{own:gameState.match?.score?.[0]??0,rival:gameState.match?.score?.[1]??0}}:duel);
            controller?.capture();return active;
        },
        bot,action,
        dispose:()=>{updates.abort();surface?.removeEventListener("pointerdown",outside,true);surface?.removeEventListener("pointerup",endCross,true);view?.dispose();controller?.dispose();bench.dispose();balls.forEach(ball=>ball.dispose());panel?.dispose();},
        inspectPlayers:()=>panel?.inspect()??[],
        active:()=>bench.active||balls.some(ball=>ball.active()),
        aiming:()=>!!view?.mode||aiming.size>0,
        touched:()=>balls.some(ball=>ball.touched()),
        inspect:()=>balls[0].inspect(),
        inspectAll:()=>balls.map(ball=>ball.inspect()),
    };
}
