import {createAthlete} from './court-athlete.js';
import * as THREE from 'three';
import {assistedVelocity,dribbleSpeed,intendedTarget,shotProfile,attemptProfile} from './court-game-rules.js';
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

export function createCourtBall({stage,scene,camera,orbit,request,reduce,onScore=()=>{},atlasUrl=defaultAtlas,ballId=1,getSkills=()=>null,startAttempt=()=>null,isSelected=()=>true,onBlur=()=>{},onSelect=()=>{},onAimChange=active=>{orbit.enabled=!active;}}) {
    const accent=ballId===1?'#e98a32':ballId===2?'#428eea':'#48aa6d';
    const group=new THREE.Group();scene.add(group);
    const athlete=createAthlete(group,ballId,accent);
    const feet=athlete.feet;
    let pendingShot=null,remoteAthlete=false;
    const texture=new THREE.TextureLoader().load(atlasUrl,request,undefined,()=>request());
    texture.colorSpace=THREE.SRGBColorSpace;
    texture.repeat.set(.25,.25);texture.offset.set(0,.75);
    texture.magFilter=THREE.LinearFilter;texture.minFilter=THREE.LinearFilter;
    texture.generateMipmaps=false;
    const sprite=new THREE.Sprite(new THREE.SpriteMaterial({map:texture,transparent:true,alphaTest:.02,depthWrite:false,toneMapped:false}));
    sprite.scale.setScalar(R*2);if(ballId===3)sprite.material.color.set(0x9bffc8);group.add(sprite);
    const shadow=new THREE.Mesh(new THREE.CircleGeometry(R*1.25,24),new THREE.MeshBasicMaterial({color:0x151515,transparent:true,opacity:.22,depthWrite:false}));
    shadow.rotation.x=-Math.PI/2;group.add(shadow);
    const guide=new THREE.Line(new THREE.BufferGeometry(),new THREE.LineDashedMaterial({color:0x36b96b,dashSize:.24,gapSize:.18,transparent:true,opacity:.95,depthTest:false}));
    guide.renderOrder=10;guide.visible=false;group.add(guide);
    const aimRim=new THREE.Mesh(new THREE.TorusGeometry(.23,.034,8,40),new THREE.MeshBasicMaterial({color:0x50e88c,transparent:true,opacity:.78,depthWrite:false,toneMapped:false}));
    aimRim.rotation.x=Math.PI/2;aimRim.visible=false;group.add(aimRim);
    const target=document.createElement('button');
    target.type='button';target.setAttribute('aria-label','Игрок. Потяните к мячу для подбора');
    target.className='app-court-ball-target';target.dataset.ballId=String(ballId);
    Object.assign(target.style,{position:'absolute',zIndex:'2',padding:'0',border:'0',background:'transparent',borderRadius:'50%',touchAction:'none',cursor:'grab',transform:'translate(-50%,-50%)'});
    stage.append(target);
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
    function selectBall(){if(!controllable)return;everTouched=true;onSelect();request();}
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
    const scoreValue=document.createElement('span');
    score.append(ballIcon,scoreValue);score.setAttribute('aria-label','Счёт мяча '+ballId);
    function displayScore(){scoreValue.textContent=String(points);}
    displayScore();
    function cancelAim(){
        const captured=aim;aim=null;
        if(captured){if(target.hasPointerCapture(captured.id))target.releasePointerCapture(captured.id);onAimChange(false);}guide.visible=false;aimRim.visible=false;vector.style.display='none';target.style.cursor='grab';
    }
    function retrieve(){
        finishAttempt(false);resetSerial++;bankPlan=null;cancelAim();flying=false;dribbling=false;held=false;target.setAttribute('aria-label','Игрок. Потяните к мячу для подбора');moveLeft=0;pendingShot=null;remoteAthlete=false;if(cfg)athlete.reset(home,cfg);vel.set(0,0,0);pos.copy(home);elapsed=0;accumulator=0;spin=0;lastScore=-1;if(everTouched)scheduleHint();request();
    }
    reset.addEventListener('click',e=>{e?.stopPropagation();if(controllable){selectBall();retrieve();}});
    function rebuild(config,model){
        cfg=config;model.updateMatrixWorld(true);boxes=[];rings=[];
        const addCollider=(o,bounds)=>{boxes.push({kind:o.name,center:o.getWorldPosition(new THREE.Vector3()),bounds,inverse:o.matrixWorld.clone().invert(),rotation:new THREE.Matrix3().setFromMatrix4(o.matrixWorld),worldBounds:bounds.clone().applyMatrix4(o.matrixWorld).expandByScalar(R)});};
        model.traverse(o=>{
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
        home.set(config.half?config.L*.14:0,R,(ballId===1?1:ballId===2?-1:0)*Math.min(config.W*.13,2));
        retrieve();
    }
    let lastShot=null,bankPlan=null,attempt=null;
    function finishAttempt(made,ring=null,scoring=null){
        if(!attempt)return;
        const current=attempt;attempt=null;
        const profile=ring?shotProfile(shotOrigin,ring,scoring,cfg.L,null):current.profile;
        current.record({kind:profile.key,aimedKind:current.profile.key,cap:Math.round(profile.maximum*1000),made});
    }
    function prepareShot(dx,dy){
        const raw=shotVelocity(dx,dy,camera,cfg.L);
        if(raw.length()<.45)return;
        athlete.face(raw);
        pendingShot=raw;
        athlete.startShot();
        request();
    }
    function launch(){
        const raw=pendingShot;pendingShot=null;
        pos.copy(athlete.release());
        shotOrigin.copy(feet);
        bankPlan=null;
        const velocity=assistedVelocity(pos,raw,rings,cfg.L,getSkills(),Math.random,G,result=>{lastShot=result;bankPlan=result.bank??null;},shotOrigin);
        const record=startAttempt(),profile=attemptProfile(pos,raw,rings,cfg.L,shotOrigin);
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
    function walkDestination(dx,dy,start=aim){
        // A drag begins at the torso, while the loose ball lies on the floor.
        if(start&&!flying&&!dribbling){
            const rect=stage.getBoundingClientRect(),ball=pos.clone().project(camera);
            if(Math.hypot(start.x+dx-rect.left-(1+ball.x)*rect.width/2,start.y+dy-rect.top-(1-ball.y)*rect.height/2)<20)
                return pos.clone().setY(0);
        }
        const scale=(camera.top-camera.bottom)/Math.max(1,stage.clientHeight);
        const right=new THREE.Vector3().setFromMatrixColumn(camera.matrixWorld,0);
        right.y=0;right.normalize();
        const forward=camera.getWorldDirection(new THREE.Vector3());
        const elevation=Math.max(.2,Math.abs(forward.y));forward.y=0;forward.normalize();
        const end=feet.clone().addScaledVector(right,dx*scale).addScaledVector(forward,-dy*scale/elevation);
        end.x=THREE.MathUtils.clamp(end.x,-cfg.L/2+.6,cfg.L/2-.6);
        end.z=THREE.MathUtils.clamp(end.z,-cfg.W/2+.6,cfg.W/2-.6);
        return end;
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
    target.addEventListener('pointerdown',e=>{
        if(!controllable||!cfg||athlete.busy||aim||orbit.enabled===false||e.button!==0)return;
        e.preventDefault();e.stopPropagation();
        const selected=isSelected();touchBall();moveLeft=0;
        aim={selected,id:e.pointerId,x:e.clientX,y:e.clientY,dx:0,dy:0,started:performance.now(),maxDrag:0};
        onAimChange(true);target.setPointerCapture(e.pointerId);target.style.cursor='grabbing';request();
    });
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
            if(wasSelected)toggleDribble();
        }else if(Math.hypot(dx,dy)>=5){
            if(held)prepareShot(dx,dy);
            else move(dx,dy,gesture);
        }
        scheduleHint();request();
    });
    function move(dx,dy,gesture){
        destination.copy(walkDestination(dx,dy,gesture));
        moveDirection.subVectors(destination,feet);
        moveLeft=moveDirection.length();
        const start=feet.clone().project(camera);
        const screenDistance=point=>Math.hypot((point.x-start.x)*stage.clientWidth/2,(point.y-start.y)*stage.clientHeight/2);
        const maxVector=Math.max(...[-1,1].flatMap(a=>[-1,1].map(b=>screenDistance(new THREE.Vector3(a*(cfg.L/2-.6),0,b*(cfg.W/2-.6)).project(camera)))));
        moveSpeed=dribbleSpeed(screenDistance(destination.clone().project(camera)),maxVector,getSkills()?.speed);
    }
    for(const event of ['pointercancel','lostpointercapture'])target.addEventListener(event,e=>{if(aim?.id===e.pointerId){cancelAim();scheduleHint();request();}});
    target.addEventListener('keydown',e=>{
        if(!controllable||athlete.busy||!cfg||aim)return;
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
        const plan=bankPlan;
        if(plan&&box.kind==='backboard'&&Math.abs(box.center.x-plan.x)<.6&&normal.x*plan.inside>.9&&vel.dot(normal)<0){
            bankPlan=null;
            // Redirect only after an actual rebound from the front face.
            const time=.30;
            const targetZ=plan.z+(plan.success?0:plan.missSide*.60);
            vel.set((plan.x-pos.x)/time,(plan.y-pos.y+.5*G*time*time)/time,(targetZ-pos.z)/time);
            if(lastShot)lastShot.boardContact=true;
        }else{if(plan&&vel.dot(normal)<0)bankPlan=null;reflect(normal);}
    }
    function collideRing({center:ring,scoring},index){
        const dx=pos.x-ring.x,dz=pos.z-ring.z,rad=Math.hypot(dx,dz);
        const near=local.set(ring.x+(rad>1e-8?dx/rad*.23:.23),ring.y,ring.z+(rad>1e-8?dz/rad*.23:0));
        normal.copy(pos).sub(near);
        const distance=normal.length();
        if(distance<R+.025&&distance>1e-8){
            normal.divideScalar(distance);pos.addScaledVector(normal,R+.025-distance+.0001);if(vel.dot(normal)<0)bankPlan=null;reflect(normal,.72);
            return;
        }
        if(lastScore!==index&&vel.y<0&&prev.y>ring.y&&pos.y<=ring.y){
            const t=(prev.y-ring.y)/(prev.y-pos.y);
            const x=THREE.MathUtils.lerp(prev.x,pos.x,t)-ring.x,z=THREE.MathUtils.lerp(prev.z,pos.z,t)-ring.z;
            if(Math.hypot(x,z)<.23-.025-R){lastScore=index;const earned=pointsForShot(shotOrigin,ring.x,scoring);points+=earned;displayScore();finishAttempt(true,ring,scoring);onScore(index,vel.clone(),earned);}
        }
    }
    function step(){
        prev.copy(pos);pos.addScaledVector(vel,STEP);pos.y-=.5*G*STEP*STEP;vel.y-=G*STEP;
        for(const box of boxes)collideBox(box);
        for(let i=0;i<rings.length;i++)collideRing(rings[i],i);
        if(pos.y<R){
            pos.y=R;
            if(vel.y<0)vel.y=Math.abs(vel.y)*.64;
            if(vel.y<.35)vel.y=0;
            vel.x*=.975;vel.z*=.975;
        }
        if(pos.y<=R+.005&&vel.y===0){vel.x*=.986;vel.z*=.986;}
        elapsed+=STEP;spin+=vel.length()*STEP/(2*Math.PI*R);
        const settled=pos.y<=R+.01&&vel.length()<.12;
        if(settled||elapsed>16){
            if(settled)pos.y=R;
            finishAttempt(false);flying=false;vel.set(0,0,0);scheduleHint();
        }
        if(Math.abs(pos.x)>cfg.L/2+1.6||Math.abs(pos.z)>cfg.W/2+1.6||pos.y>Math.max(30,cfg.ceiling||0)+5)retrieve();
    }
    function update(dt,viewport,physicsOnly=false){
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
                dribbleTime=THREE.MathUtils.lerp(a.dribbleClock??0,b.dribbleClock??0,t);
                // Interpolate every recorded point, not just network snapshots.
                pos.fromArray(a.position).lerp(local.fromArray(b.position),t);
                spin=THREE.MathUtils.lerp(a.spin,b.spin,t);
                // Recreate the same bounce cycle between samples, including floor contact.
                if(a.dribbling&&b.dribbling&&a.resetSerial===b.resetSerial&&Number.isFinite(a.dribbleClock)&&Number.isFinite(b.dribbleClock)&&b.dribbleClock>=a.dribbleClock){
                    const phase=(THREE.MathUtils.lerp(a.dribbleClock,b.dribbleClock,t)/.48+.5)%1;
                    pos.y=R+.93*4*phase*(1-phase);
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
        if(controllable&&flying){
            accumulator+=Math.min(.15,dt/1000);
            while(accumulator>=STEP&&flying){accumulator-=STEP;step();}
        }
        if(controllable){
            const seconds=Math.min(.1,dt/1000);
            const picking=athlete.picking;
            athlete.tick(seconds);
            if(pendingShot&&!athlete.preparing)launch();
            if(picking&&!athlete.picking){held=true;toggleDribble();}
            let travel=!aim&&!athlete.busy?Math.min(moveLeft,moveSpeed*seconds):0;
            if(travel>0){
                moveDirection.subVectors(destination,feet).normalize();
                if(!dribbling&&!flying)travel=athlete.stopAtBall(pos,moveDirection,travel);
                moveLeft=Math.max(0,moveLeft-travel);
                spin+=dribbling?travel/(2*Math.PI*R):0;
            }
            athlete.walk(moveDirection,travel,seconds);
            if(!athlete.busy&&!flying&&!held&&!dribbling&&!aim&&pos.y<=R+.01&&athlete.collect(pos)){
                moveLeft=0;hideHint();
            }
            if(dribbling&&!aim)dribbleTime+=seconds;
            if(held||dribbling||athlete.picking){
                athlete.carry(pos,dribbling,dribbleTime);
                vel.set(0,0,0);
                for(const box of boxes)collideBox(box);
            }
        }
        if(physicsOnly)return;
        athlete.render(dt/1000,controllable&&isSelected(),dribbling,held,dribbleTime,controllable||remoteAthlete);
        const frame=reduce?0:Math.floor(spin*16)%16;
        texture.offset.set((frame%4)/4,(3-Math.floor(frame/4))/4);
        sprite.position.copy(pos);
        shadow.position.set(pos.x,.065,pos.z);shadow.scale.setScalar(Math.max(.5,1-pos.y*.06));
        shadow.material.opacity=.23/(1+pos.y*.25);
        // Spectators see the pose but cannot control it.
        if(!controllable)return playbackActive||!!remote&&pos.distanceToSquared(remote.position)>.000001;
        const width=viewport?.width??stage.clientWidth,height=viewport?.height??stage.clientHeight;
        // A stable touch target spans the torso and feet even when the ball is elsewhere.
        projected.copy(feet).setY(.92).project(camera);
        const x=(projected.x+1)*width/2,y=(1-projected.y)*height/2;
        const scale=height/(camera.top-camera.bottom);
        const hit=Math.max(40,.65*scale+16),targetHeight=Math.max(44,1.85*scale+12);
        target.style.width=hit+'px';target.style.height=targetHeight+'px';
        target.style.left=x+'px';target.style.top=y+'px';target.style.borderRadius='999px';
        const selected=isSelected();
        hud.style.borderColor=selected?accent:'transparent';
        hud.style.background=selected?accent+'33':'transparent';
        score.setAttribute('aria-pressed',String(selected));
        vector.style.left=x+'px';vector.style.top=y+'px';
        target.style.pointerEvents=athlete.busy?'none':'auto';target.tabIndex=athlete.busy?-1:0;
        target.hidden=!aim&&(Math.abs(projected.x)>1||Math.abs(projected.y)>1);
        const showHint=hintReady&&!aim&&!athlete.busy&&!dribbling&&!held&&moveLeft===0&&!target.hidden&&!flying;
        if(hint.hidden===showHint){hint.hidden=!showHint;if(showHint)hintMotion?.play();else hintMotion?.pause();}
        hint.style.left=x+'px';hint.style.top=(y-targetHeight/2-3)+'px';
        return flying||dribbling&&!aim||moveLeft>0||athlete.busy||athlete.moving;
    }
    function setMode(control,visible){
        if(control===controllable&&visible===visibleBall)return;
        clearRemoteContact();
        if(controllable&&!control){attempt=null;cancelAim();moveLeft=0;}
        if(control&&!controllable){pendingShot=null;remote=null;remoteSeq=-1;playback.clear();playbackActive=false;}
        controllable=control;visibleBall=visible;group.visible=visible;hud.hidden=!visible;
        // Inline display was set on the original HUD; hidden must override it.
        hud.style.display=visible?'flex':'none';
        score.disabled=!control;reset.disabled=!control;
        if(!visible||!control){target.hidden=true;hint.hidden=true;hintMotion?.pause();hud.style.borderColor='transparent';hud.style.background='transparent';score.setAttribute('aria-pressed','false');}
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
        remoteAthlete=athlete.replay(state);dribbleTime=state.dribbleClock??0;remoteSeq=state.sequence;remote={position:new THREE.Vector3(...state.position),spin:state.spin};
        points=state.score;flying=state.flying;dribbling=state.dribbling;held=state.held;
        vel.fromArray(state.velocity);spin=state.spin;displayScore();request();
    }
    function resetLocal(clearScore=false){
        attempt=null;
        remote=null;remoteSeq=-1;playback.clear();playbackActive=false;clearRemoteContact();if(clearScore){points=0;displayScore();}
        retrieve();
    }
    function collisionBody(){
        if(!visibleBall||!controllable||held||athlete.picking||aim&&dribbling)return null;
        let velocity=vel;
        if(dribbling){
            velocity=new THREE.Vector3();
            if(moveLeft>0)velocity.copy(moveDirection).setY(0).normalize().multiplyScalar(moveSpeed);
            const phase=(dribbleTime/.48+.5)%1;
            velocity.y=.93*4*(1-2*phase)/.48;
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
    function snapshot(){return {ballId,athlete:athlete.snapshot(),position:pos.toArray(),velocity:vel.toArray(),flying,dribbling,held,spin,score:points,ring:lastScore<0?null:lastScore,resetSerial,dribbleClock:dribbleTime};}
    function dispose(){
        if(disposed)return;disposed=true;cancelAim();scene.remove(group);athlete.dispose();
        clearTimeout(hintTimer);hintMotion?.cancel();hint.remove();target.remove();vector.remove();hud.remove();texture.dispose();sprite.material.dispose();
        shadow.geometry.dispose();shadow.material.dispose();guide.geometry.dispose();guide.material.dispose();aimRim.geometry.dispose();aimRim.material.dispose();
    }
    return {hud,select:selectBall,rebuild,update,dispose,setMode,applyRemote,applyRemoteBatch,resetLocal,snapshot,collisionBody,stationaryBody,remoteSweep:()=>remoteSweep,consumeRemoteImpact,receiveImpact,score:()=>points,active:()=>visibleBall&&(playbackActive||flying||!!aim||dribbling||moveLeft>0||athlete.busy),aiming:()=>!!aim,touched:()=>everTouched,
        inspect:()=>({ballId,athlete:athlete.snapshot(),held,selected:isSelected(),position:pos.toArray(),velocity:vel.toArray(),flying,aiming:!!aim,dribbling,touched:everTouched,moveLeft,moveSpeed,lastShot,aimTarget:aimRim.visible?aimRim.position.toArray():null,score:points,colliders:boxes.length,rings:rings.length})};
}

export function createCourtBalls(options) {
    const aiming=new Set();let selected=-1,panel=null,controller=null,gameState=null;
    const clearSelection=()=>{
        if(aiming.size)return;
        selected=-1;options.request();
    };
    options.orbit.domElement?.addEventListener('pointerdown',clearSelection,true);
    const atlases=[defaultAtlas,'/images/court-ball-striped-16.webp'];if(options.courtId)atlases.push(defaultAtlas);
    const balls=atlases.map((atlasUrl,index)=>
        createCourtBall({...options,atlasUrl,ballId:index+1,getSkills:()=>panel?.skills(index)??null,startAttempt:()=>panel?.shotRecorder(index),isSelected:()=>selected===index,onBlur:clearSelection,onSelect:()=>{selected=index;panel?.select(index);options.request();},onAimChange:active=>{
            if(active)aiming.add(index);else aiming.delete(index);
            options.orbit.enabled=aiming.size===0;
        }}));
    if(options.players?.length)panel=createCourtPlayerPanel(options.stage,options.players,balls,options.request,options.courtId);
    let modeKey=null;
    function setLive(state){
        const previous=gameState;gameState=state;
        const expanded=options.root?.classList.contains('is-expanded')&&location.hash==='#game';
        const own=state?.ownBall;
        const key=JSON.stringify([expanded,!!state,own,state?.capacity,state?.players.map(p=>p.ballId)]);
        if(key===modeKey)return;modeKey=key;
        selected=-1;
        panel?.setLive(state,expanded);
        balls.forEach((ball,index)=>{
            const id=index+1;
            const visible=state?id<=state.capacity&&state.players.some(p=>p.ballId===id):id<=2&&expanded;
            const control=visible&&expanded&&(!state||own===id);
            if(!state&&previous)ball.resetLocal(true);
            ball.setMode(control,visible);
        });
    }
    if(options.courtId){
        controller=createCourtLive({...options,viewer:options.players?.[0]??null,balls,setLive});
        setLive(null);
    }

    const contactNormal=new THREE.Vector3();
    function collideBalls(){
        let changed=false;
        for(let i=0;i<balls.length;i++)for(let j=i+1;j<balls.length;j++){
            const a=balls[i].collisionBody(),b=balls[j].collisionBody();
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
        rebuild:(...args)=>balls.forEach(ball=>ball.rebuild(...args)),
        update:(dt,viewport)=>{
            let active=false;
            const own=gameState?.ownBall?balls[gameState.ownBall-1]:null;
            const before=own?.stationaryBody();
            // Keep the two locally owned bodies on the same small physics
            // timestep; render their DOM/WebGL overlays only once per frame.
            if(!gameState&&dt>0&&balls.some(ball=>ball.collisionBody()?.moving)){
                let remaining=Math.min(150,dt);
                while(remaining>1e-6){
                    const slice=Math.min(1000/240,remaining);
                    for(const ball of balls)ball.update(slice,viewport,true);
                    collideBalls();remaining-=slice;
                }
                for(const ball of balls)if(ball.update(0,viewport))active=true;
            }else for(const ball of balls)if(ball.update(dt,viewport))active=true;
            if(own&&collideOnline(own,before)){own.update(0,viewport);active=true;}
            controller?.capture();return active;
        },
        dispose:()=>{options.orbit.domElement?.removeEventListener("pointerdown",clearSelection,true);controller?.dispose();balls.forEach(ball=>ball.dispose());panel?.dispose();},
        inspectPlayers:()=>panel?.inspect()??[],
        active:()=>balls.some(ball=>ball.active()),
        aiming:()=>aiming.size>0,
        touched:()=>balls.some(ball=>ball.touched()),
        inspect:()=>balls[0].inspect(),
        inspectAll:()=>balls.map(ball=>ball.inspect()),
    };
}
