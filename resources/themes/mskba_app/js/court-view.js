import {PerspectiveCamera, Vector3, MathUtils} from 'three';

const directions={ArrowUp:'forward',ArrowDown:'back',ArrowLeft:'left',ArrowRight:'right',
    KeyW:'forward',KeyS:'back',KeyA:'left',KeyD:'right'};
const labels=['Общий вид','Со спины','От первого лица'];
const forward=yaw=>new Vector3(Math.sin(yaw),0,Math.cos(yaw));

// The original orthographic camera stays untouched, including its orbit pivot.
export function createCourtView({stage,root,orbit,request,camera},action,getBot,botMenu){
    const lens=new PerspectiveCamera(66,1,.045,160),canvas=orbit.domElement;
    const abort=new AbortController(),keys=new Set(),contacts=new Map();
    const listen=(el,type,fn)=>el.addEventListener(type,fn,{signal:abort.signal});
    let focus=3.5,mode=0,player=null,yaw=0,pitch=0,drag=null,bounds=null,enabled=false;
    // Camera orbit is local to this viewer. It never feeds steering or the
    // heading published to the other players.
    let inspection=null;
    function resetInspection(){
        inspection=null;
        reticle.hidden=false;
        if(mode)player?.eyes(mode===2);
    }
    const make=(tag,cls,parent,text='')=>{
        const el=document.createElement(tag);el.className=cls;el.textContent=text;parent.append(el);return el;
    };
    const picker=make('select','app-court-live-button court-view-select',stage);
    picker.setAttribute('aria-label','Вид площадки');
    labels.forEach((text,i)=>{make('option','',picker,text).value=String(i);});
    const points=make('output','court-points',stage);points.hidden=true;
    const pad=make('div','court-controls',stage);
    const move=make('div','court-pad court-move',pad),turn=make('div','court-pad court-turn',pad);
    const reticle=make('span','court-sight',pad);
    reticle.setAttribute('aria-hidden','true');
    const actions=make('div','court-actions',pad);
    function button(parent,text,label){
        const b=make('button','app-court-live-button',parent,text);b.type='button';
        b.setAttribute('aria-label',label);return b;
    }
    function arrows(parent,names,labels){
        names.forEach((name,i)=>{
            const b=button(parent,['↑','←','→','↓'][i],labels[i]);
            listen(b,'pointerdown',e=>{
                e.preventDefault();b.setPointerCapture(e.pointerId);contacts.set(e.pointerId,name);request();
            });
            const up=e=>{contacts.delete(e.pointerId);request();};
            for(const event of ['pointerup','pointercancel','lostpointercapture'])listen(b,event,up);
        });
    }
    arrows(move,['forward','left','right','back'],['Вперёд','Шаг влево','Шаг вправо','Назад']);
    arrows(turn,['up','west','east','down'],['Смотреть вверх','Поворот влево','Поворот вправо','Смотреть вниз']);
    const jump=button(move,'↥','Прыжок'),primary=button(turn,'◎','Бросок');
    const steal=button(actions,'Отбор','Отобрать мяч'),block=button(actions,'Блок','Блокировать бросок');
    const meter=make('div','court-meter',pad),marker=make('span','',meter);
    meter.hidden=true;
    const fire=(type,quality)=>{
        if(enabled&&player&&location.hash==='#game'){action(type,forward(yaw),pitch,quality);request();}
    };
    listen(steal,'click',()=>fire('steal'));listen(block,'click',()=>fire('block'));
    let charge=null,cursor=null,fakeSide=1;
    const tricks={KeyZ:-1,KeyX:2,KeyC:1,KeyV:3,KeyB:4};
    const power=()=>MathUtils.clamp((performance.now()-charge.start)/1250,0,1);
    // Intersect the actual screen ray with the receiver or rim depth. This
    // also compensates for the off-centre over-the-shoulder camera.
    function aimAtCursor(pass){
        const ahead=mode?forward(yaw):forward(player.heading);
        const cam=mode?lens:camera;
        const ring=player.basket(mode?ahead:null);
        const target=pass?getBot()?.feet:ring?.center;
        if(pass&&mode&&!inspection){
            const ray=cam.getWorldDirection(new Vector3());
            return {dir:ray.clone().setY(0).normalize(),elevation:Math.asin(ray.y),error:0};
        }
        if(inspection||!cursor||!cam)return {dir:ahead,elevation:mode?pitch:pass?null:0,error:0};
        const point=new Vector3(cursor.x,cursor.y,0).unproject(cam);
        const ray=mode?point.clone().sub(cam.position).normalize():cam.getWorldDirection(new Vector3());
        if(mode){
            const distance=target?Math.max(.5,target.clone().sub(cam.position).dot(ahead)):6;
            point.copy(cam.position).addScaledVector(ray,distance/Math.max(.1,ray.dot(ahead)));
        }else{
            const plane=pass?1.25:3.05;
            point.addScaledVector(ray,(plane-point.y)/Math.min(-.01,ray.y));
        }
        const dir=point.sub(player.feet).setY(0).normalize();
        const goal=pass?null:player.basket(dir);
        const error=mode&&goal?ray.angleTo(goal.center.clone().sub(cam.position)):0;
        return {dir:dir.lengthSq()?dir:ahead,elevation:mode?Math.asin(ray.y):pass?null:0,error};
    }
    function releaseKey(){
        const pass=charge.id==='AltLeft';
        const {dir,elevation,error}=aimAtCursor(pass);
        const strength=power();
        const quality=timing(error);
        cancel();
        if(player.carrying&&enabled&&location.hash==='#game'){
            action(pass?'pass':'shot',dir,elevation,quality,strength);
            request();
        }
    }
    function cancel(){
        if(charge)player.gather(-1);
        if(mode)cursor=null;
        charge=null;meter.hidden=true;meter.dataset.kind='';
        reticle.style.left=reticle.style.top='50%';
        request();
    }
    function timing(cursorError){
        const elapsed=(performance.now()-charge.start)/1000;
        player.gather(charge.id==='AltLeft'?Math.min(.29,elapsed):elapsed);
        marker.style.left=Math.min(100,elapsed*80)+'%';
        // Green window 550–700 ms. Holding longer never fires automatically.
        const precision=MathUtils.clamp(Math.min(elapsed/.55,(1.25-elapsed)/.55),0,1);
        if(cursorError!==undefined&&!mode)return .25+.75*precision;
        const ring=player.basket(forward(yaw));
        if(!ring)return 0;
        const aim=ring.center.clone().sub(lens.position).normalize();
        const error=cursorError??aim.angleTo(lens.getWorldDirection(new Vector3()));
        return (.25+.75*precision)*MathUtils.clamp(1-error*error*1.6,.15,1);
    }
    listen(jump,'pointerdown',e=>{
        if(e.button!==0)return;
        e.preventDefault();fire('jump');
    });
    listen(primary,'pointerdown',e=>{
        if(e.button!==0||!mode||!player||charge)return;
        e.preventDefault();
        if(!player.carrying){fire('steal');return;}
        if(player.locked)return;
        primary.setPointerCapture(e.pointerId);
        charge={id:e.pointerId,start:performance.now()};
        meter.hidden=false;timing();request();
    });
    listen(primary,'pointerup',e=>{
        if(charge?.id!==e.pointerId)return;
        const quality=timing();
        cancel();
        if(player.carrying)fire('shot',quality);
    });
    for(const event of ['pointercancel','lostpointercapture'])listen(primary,event,e=>{
        if(charge?.id===e.pointerId)cancel();
    });
    // Keyboard and assistive activation of focused buttons.
    listen(jump,'click',e=>{if(!e.pointerType&&e.detail===0)fire('jump');});
    listen(primary,'click',e=>{if(!e.pointerType&&e.detail===0&&!charge)fire(player.carrying?'shot':'steal');});
    function score(balls,duel){
        points.hidden=!enabled||!mode;
        if(points.hidden)return;
        const own=balls[player.id-1].score();
        const value=duel?own+'  :  '+balls[1].score():String(own);
        if(points.textContent!==value)points.textContent=value;
    }
    function clear(){
        cancel();contacts.clear();keys.clear();
        const id=drag?.id;
        drag=null;resetInspection();
        if(id!=null&&canvas.hasPointerCapture(id))canvas.releasePointerCapture(id);
        cursor=null;if(mode)player?.stop();
    }
    function change(next){
        clear();player?.eyes(false);
        if(next&&!mode&&player)yaw=player.heading;
        focus=3.5;mode=next;pitch=mode===2?-.23:-.19;
        picker.value=String(mode);root.dataset.courtView=String(mode);
        player?.eyes(mode===2);
        points.hidden=true;pad.hidden=!mode;turn.hidden=!mode;
        orbit.enabled=!mode;canvas.style.touchAction=mode?'none':'pan-y';
        if(mode){player.stop();orbit.enabled=false;canvas.focus({preventScroll:true});}
        request();
    }
    listen(picker,'change',()=>{change(Number(picker.value));canvas.focus({preventScroll:true});});
    listen(window,'blur',clear);listen(document,'visibilitychange',clear);
    listen(window,'keydown',e=>{
        if(!enabled||location.hash!=='#game'||e.ctrlKey||e.metaKey||e.target.closest?.('input,textarea,select,[contenteditable]'))return;
        if(e.code==='Escape'||e.code==='Tab'){clear();return;}
        if(mode&&(directions[e.code]||e.code==='ShiftLeft')){
            keys.add(directions[e.code]||'walk');e.preventDefault();request();return;
        }
        if(e.target.closest?.('button:not(.app-court-ball-target)')||e.defaultPrevented)return;
        if(e.code==='Space'||e.code==='AltLeft'){
            e.preventDefault();
            if(e.repeat||player.locked||player.performingFeint)return;
            if(charge){
                if(charge.id==='AltLeft'&&e.code==='Space'){
                    charge.id='Space';meter.dataset.kind='shot';
                }
                return;
            }
            if(!player.carrying){
                if(e.code==='Space')fire('defend');
                return;
            }
            charge={id:e.code,start:performance.now()};
            meter.dataset.kind=e.code==='Space'?'shot':'pass';
            meter.hidden=pad.hidden=false;
            timing();request();return;
        }
        if(e.repeat||e.altKey||charge)return;
        if(e.code==='KeyF'){
            e.preventDefault();
            const side=keys.has('left')?1:keys.has('right')?-1:fakeSide;
            fakeSide=-side;fire('fakePass',side);
        }else if(tricks[e.code]){
            e.preventDefault();player.feint(tricks[e.code]);request();
        }else if(['KeyE','KeyQ','KeyR'].includes(e.code)){
            e.preventDefault();fire(e.code==='KeyR'?'jump':e.code==='KeyE'?'steal':'block');
        }
    });
    listen(window,'keyup',e=>{
        keys.delete(e.code==='ShiftLeft'?'walk':directions[e.code]);
        if(charge&&charge.id===e.code){
            e.preventDefault?.();releaseKey();
        }
        request();
    });
    listen(stage,'pointermove',e=>{
        if(mode||!enabled||e.pointerType!=='mouse'||e.target===canvas)return;
        const rect=canvas.getBoundingClientRect();
        cursor={x:2*(e.clientX-rect.left)/rect.width-1,y:1-2*(e.clientY-rect.top)/rect.height};
    });
    listen(canvas,'pointerdown',e=>{
        if(!enabled||!mode||drag||e.button!==0)return;
        canvas.setPointerCapture(e.pointerId);drag={id:e.pointerId,x:e.clientX,y:e.clientY,startX:e.clientX,startY:e.clientY,travel:0};
    });
    listen(canvas,'pointermove',e=>{
        const held=!!drag&&drag.id===e.pointerId;
        const mouse=e.pointerType==='mouse';
        if(!enabled||(!held&&!mouse))return;
        if(mouse&&!held&&(!mode||charge)){
            if(!Number.isFinite(e.clientX))return;
            const rect=canvas.getBoundingClientRect();
            cursor={x:2*(e.clientX-rect.left)/rect.width-1,y:1-2*(e.clientY-rect.top)/rect.height};
            if(charge)request();
            return;
        }
        if(!mode||(!held&&e.buttons))return;
        const dx=held?e.clientX-drag.x:e.movementX||0;
        const dy=held?e.clientY-drag.y:e.movementY||0;
        if(held){
            drag.travel=Math.max(drag.travel,Math.hypot(e.clientX-drag.startX,e.clientY-drag.startY));
            if(mouse&&!drag.orbit){
                if(drag.travel<5)return;
                drag.orbit=true;cursor=null;
                reticle.style.left=reticle.style.top='50%';
                inspection={angle:0,elevation:.36};
                reticle.hidden=true;
                player.eyes(false);
            }
            drag.x=e.clientX;drag.y=e.clientY;
        }
        if(mouse&&held){
            const rect=canvas.getBoundingClientRect();
            // A sweep from the centre to either edge can complete a turn.
            inspection.angle-=dx*4*Math.PI/Math.max(1,rect.width);
            inspection.elevation=MathUtils.clamp(inspection.elevation+dy*2/Math.max(1,rect.height),-.16,1.3);
        }else{
            const scale=mouse ? .004 : .006;
            yaw-=dx*scale;pitch=MathUtils.clamp(pitch-dy*scale,mode===1?-.62:-1.15,mode===1?-.10:1.08);
        }
        request();
    });
    function end(e){
        if(!drag||drag.id!==e.pointerId)return;
        const bot=getBot(),tap=!drag.orbit&&drag.travel<7;
        drag=null;
        if(inspection){resetInspection();request();}
        if(!mode||!tap||!bot)return;
        const rect=canvas.getBoundingClientRect();
        const center=bot.feet.clone().setY(bot.height/2).project(lens);
        if(Math.abs(center.z)>1)return;
        const x=rect.left+(1+center.x)*rect.width/2,y=rect.top+(1-center.y)*rect.height/2;
        const radius=rect.height/(2*Math.tan(lens.fov*Math.PI/360)*Math.max(.4,bot.feet.distanceTo(lens.position)));
        if(Math.abs(x-e.clientX)<Math.max(20,.44*radius)&&Math.abs(y-e.clientY)<Math.max(22,bot.height*radius/2))botMenu();
    }
    listen(canvas,'pointerup',end);
    for(const event of ['pointercancel','lostpointercapture'])listen(canvas,event,e=>{if(drag?.id===e.pointerId){drag=null;resetInspection();request();}});
    function tick(dt,opponent){
        if(!enabled)return false;
        const defense=!!opponent&&!player.carrying;
        steal.hidden=!!mode||!defense;
        block.hidden=!defense;
        if(charge){
            if(!player.carrying||player.locked)cancel();
            else timing();
        }
        const icon=player.carrying?'◎':'✋';
        if(primary.textContent!==icon){
            primary.textContent=icon;
            primary.setAttribute('aria-label',player.carrying?'Бросок':'Отобрать мяч');
        }
        primary.disabled=!player.carrying&&!opponent;
        pad.hidden=!mode&&!defense&&!charge;
        if(cursor&&typeof charge?.id==='string'){
            reticle.style.left=(cursor.x+1)*50+'%';
            reticle.style.top=(1-cursor.y)*50+'%';
        }
        if(!mode)return !!charge;
        const held=new Set([...contacts.values(),...keys]);
        const axis=(a,b)=>Number(held.has(a))-Number(held.has(b));
        yaw+=axis('west','east')*2.35*dt;
        pitch=MathUtils.clamp(pitch+axis('up','down')*1.6*dt,mode===1?-.62:-1.15,mode===1?-.10:1.08);
        yaw=Math.atan2(Math.sin(yaw),Math.cos(yaw));
        const dir=forward(yaw);
        const motion=dir.clone().multiplyScalar(axis('forward','back'))
            .addScaledVector(new Vector3(-dir.z,0,dir.x),axis('right','left')).normalize();
        player.steer(motion,dir,dt,held.has('walk'));
        const ring=mode===1&&player.carrying?player.basket(dir):null;
        const range=ring?Math.max(.5,ring.center.clone().sub(player.feet).dot(dir)):3.5;
        focus+=(range-focus)*(1-Math.exp(-dt*10));
        return !!charge||held.size>0||Math.abs(focus-range)>.01;
    }
    function frame(w,h){
        if(!mode||!player||!bounds)return null;
        const dir=forward(yaw);
        lens.aspect=w/h;
        lens.fov=mode===2?76:65;
        lens.updateProjectionMatrix();
        const pos=lens.position.copy(player.feet);
        if(inspection){
            const axis=forward(yaw+inspection.angle);
            const center=player.feet.clone().setY(player.height*.55+player.lift);
            const elevation=inspection.elevation;
            let radius=3.55*Math.cos(elevation);
            for(const [key,extent] of [['x',bounds.L],['z',bounds.W]]){
                if(Math.abs(axis[key])<.001)continue;
                radius=Math.min(radius,(extent/2+.24+Math.sign(axis[key])*center[key])/Math.abs(axis[key]));
            }
            pos.copy(center).addScaledVector(axis,-radius);
            // Raise the camera progressively where a wall shortens the boom.
            const rise=3.55*Math.sin(elevation);
            pos.y+=MathUtils.lerp(Math.max(rise,2.1),rise,MathUtils.smoothstep(radius,.55,2.25));
            lens.lookAt(center);
            lens.updateMatrixWorld();
            return lens;
        }
        if(mode===1){
            // Shorten the boom at the wall instead of looking through the wall.
            let distance=3.45;
            for(const [axis,extent] of [['x',bounds.L],['z',bounds.W]]){
                if(Math.abs(dir[axis])<.001)continue;
                distance=Math.min(distance,(extent/2+.24+Math.sign(dir[axis])*pos[axis])/Math.abs(dir[axis]));
            }
            pos.addScaledVector(dir,-Math.max(.22,distance));
            // Look over the shoulder so the torso does not mask a loose ball straight ahead.
            const shoulder=new Vector3(-dir.z,0,dir.x);
            const origin=pos.clone();
            pos.addScaledVector(shoulder,Math.min(.86,distance*.25));
            pos.x=MathUtils.clamp(pos.x,-bounds.L/2-.24,bounds.L/2+.24);
            pos.z=MathUtils.clamp(pos.z,-bounds.W/2-.24,bounds.W/2+.24);
            dir.multiplyScalar(distance+focus).add(origin).sub(pos).normalize();
            pos.y=player.height+.7+Math.max(0,1.9-distance)*.78;
            player.eyes(false);
            const horizontal=Math.max(.15,Math.hypot(pos.x-player.feet.x,pos.z-player.feet.z));
            const low=Math.atan2(-pos.y,horizontal),high=Math.atan2(player.height-pos.y,horizontal);
            const half=lens.fov*Math.PI/360-.065;
            pitch=MathUtils.clamp(pitch,high-half,Math.max(high-half,low+half));
            if(distance<1.6)dir.copy(player.feet).sub(pos).setY(0).normalize();
        }else{
            pos.y=player.height-.12;
            pos.addScaledVector(dir,.09);
        }
        pos.y+=player.lift;
        lens.lookAt(pos.clone().add(dir).setY(pos.y+Math.tan(pitch)));
        lens.updateMatrixWorld();
        return lens;
    }
    root.dataset.courtView="0";picker.hidden=pad.hidden=true;
    return {tick,frame,score,get mode(){return mode;},rebuild(cfg){bounds=cfg;},
        assign(next){
            if(player!==next){change(0);player=next;}
            enabled=!!next;picker.hidden=!enabled;
            if(!enabled)pad.hidden=true;
        },
        dispose(){clear();abort.abort();picker.remove();pad.remove();points.remove();delete root.dataset.courtView;}
    };
}
