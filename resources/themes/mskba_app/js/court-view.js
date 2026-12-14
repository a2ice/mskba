import {PerspectiveCamera, Vector3, MathUtils, Raycaster} from 'three';
import {passElevation} from './court-game-rules.js';

// The reticle chooses a ray. Nearby bodies provide depth only, never a
// replacement direction. Otherwise aim at the first floor contact.
export function aimPass(camera,cursor,player,players,strength,behind=false){
    const caster=new Raycaster();
    caster.setFromCamera(cursor??{x:0,y:0},camera);
    const {origin,direction}=caster.ray;
    const flat=direction.x**2+direction.z**2;
    let depth=Infinity;
    for(const other of players){
        if(!other.visible||other.id===player.id)continue;
        const delta=other.feet.clone().sub(origin);
        const t=(delta.x*direction.x+delta.z*direction.z)/Math.max(flat,1e-6);
        if(t<=0||t>=depth)continue;
        const y=origin.y+t*direction.y-other.lift;
        if(y>=.12&&y<=other.height+.45&&Math.hypot(delta.x-t*direction.x,delta.z-t*direction.z)<.65)depth=t;
    }
    if(!Number.isFinite(depth)){
        const floor=direction.y<-.01?(.12-origin.y)/direction.y:Infinity;
        depth=Math.min(floor,origin.distanceTo(player.feet)+12);
    }
    const offset=caster.ray.at(depth,new Vector3()).sub(player.feet);
    const rise=offset.y-player.height*(behind?.54:.68)-player.lift;
    offset.y=0;
    const range=offset.length();
    const lateral=behind?player.side*.47:0;
    const along=Math.sqrt(Math.max(0,range*range-lateral*lateral));
    const dir=range>.5?offset.normalize():direction.clone().setY(0).normalize();
    if(behind)dir.applyAxisAngle(new Vector3(0,1,0),-Math.atan2(lateral,along));
    return {dir,elevation:passElevation(Math.max(.12,along-(behind?-.16:.42)),rise,strength)};
}

const directions={ArrowUp:'forward',ArrowDown:'back',ArrowLeft:'left',ArrowRight:'right',
    KeyW:'forward',KeyS:'back',KeyA:'left',KeyD:'right'};
const labels=['Общий вид','Со спины','От первого лица'];
const bindings=[
    ['KeyW','Вперёд'],['KeyS','Назад'],['KeyA','Влево'],['KeyD','Вправо'],
    ['ArrowUp','Вперёд (доп.)'],['ArrowDown','Назад (доп.)'],['ArrowLeft','Влево (доп.)'],['ArrowRight','Вправо (доп.)'],
    ['ShiftLeft','Шаг'],['Space','Бросок / защита'],['AltLeft','Пас (с броском — стэпбэк)'],['KeyR','Прыжок / подбор'],
    ['KeyE','Отбор'],['KeyQ','Блок'],['KeyF','Ложный пас'],['KeyG','Запросить пас (удерживать)'],
    ['KeyZ','Спин влево'],['KeyC','Спин вправо'],['KeyX','Между ног'],['KeyV','Перед собой'],['KeyB','За спиной'],
];
const defaults=()=>Object.fromEntries(bindings.map(([code])=>[code,code]));
const storageKey='mskba:court-controls:v1';
const validKey=code=>/^(Key[A-Z]|Digit[0-9]|Arrow(Up|Down|Left|Right)|Space|Alt(Left|Right)|Shift(Left|Right)|Enter|Numpad[0-9])$/.test(code);
const keyName=code=>({Space:'Пробел',AltLeft:'Alt',AltRight:'Alt (прав.)',ShiftLeft:'Shift',ShiftRight:'Shift (прав.)',ArrowUp:'↑',ArrowDown:'↓',ArrowLeft:'←',ArrowRight:'→'}[code]||code.replace(/^Key|^Digit/,''));
function loadBindings(){
    const result=defaults();
    try{
        const saved=JSON.parse(localStorage.getItem(storageKey)||'{}');
        for(const [code] of bindings)if(typeof saved[code]==='string'&&validKey(saved[code]))result[code]=saved[code];
        // Preserve old custom bindings if G was already assigned to another action.
        if(!saved.KeyG&&Object.entries(result).some(([code,key])=>code!=='KeyG'&&key==='KeyG')){
            result.KeyG=['KeyT','KeyH','KeyY','KeyU','KeyI','KeyJ','KeyK','KeyL','Digit0'].find(key=>!Object.values(result).includes(key))||'KeyG';
        }
        if(new Set(Object.values(result)).size!==bindings.length)return defaults();
    }catch{}
    return result;
}

const forward=yaw=>new Vector3(Math.sin(yaw),0,Math.cos(yaw));

// The original orthographic camera stays untouched, including its orbit pivot.
export function createCourtView({stage,root,orbit,request,camera},action,getBot,botMenu,players=[]){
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
    const seatButton=make('button','app-court-live-button court-seat-action',stage,'Сесть на скамейку');
    seatButton.type='button';seatButton.hidden=true;
    listen(seatButton,'click',()=>{
        action('seat');
        if(player?.seated)yaw=player.heading;
        request();
    });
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
                e.preventDefault();b.setPointerCapture(e.pointerId);contacts.set(e.pointerId,name);if(name==='back')tryMobileStepBack();request();
            });
            const up=e=>{contacts.delete(e.pointerId);request();};
            for(const event of ['pointerup','pointercancel','lostpointercapture'])listen(b,event,up);
        });
    }
    arrows(move,['forward','left','right','back'],['Вперёд','Шаг влево','Шаг вправо','Назад']);
    // The right pad is an action cluster. Swipe the court itself to look around.
    const topAction=button(turn,'↑','Прыжок / подбор / запрос паса');
    const spinAction=button(turn,'⟳','Спин-мув');
    const crossAction=button(turn,'⇄','Перевод мяча');
    const passAction=button(turn,'➤','Пас / двойной тап — за спиной / свайп — ложный пас');
    topAction.classList.add('court-context-action');spinAction.classList.add('court-context-action');
    crossAction.classList.add('court-context-action');passAction.classList.add('court-context-action');
    const jump=button(move,'↥','Прыжок'),primary=button(turn,'◎','Бросок');
    const steal=button(actions,'Отбор','Отобрать мяч'),block=button(actions,'Блок','Блокировать бросок');
    const callPass=button(actions,'Запросить пас','Запросить пас (удерживать)');
    callPass.hidden=true;callPass.setAttribute('aria-pressed','false');
    const passInputs=new Set();
    let passEnabled=false;
    function setPassInput(source,active){
        const before=passInputs.size>0;
        if(active){if(!passEnabled||player?.carrying)return;passInputs.add(source);}
        else passInputs.delete(source);
        const after=passInputs.size>0;
        if(before!==after){
            callPass.setAttribute('aria-pressed',String(after));
            topAction.setAttribute('aria-pressed',String(passInputs.has(topPress?.id)));
            passAction.setAttribute('aria-pressed',String(passInputs.has(lowerPress?.id)));
            fire('requestPass',after);request();
        }
    }
    function clearPass(){
        if(!passInputs.size)return;
        passInputs.clear();callPass.setAttribute('aria-pressed','false');topAction.setAttribute('aria-pressed','false');passAction.setAttribute('aria-pressed','false');
        player?.signalPass(false);action('requestPass',null,null,false);request();
    }
    listen(callPass,'pointerdown',e=>{
        if(e.button!==0)return;e.preventDefault();
        callPass.setPointerCapture(e.pointerId);setPassInput(e.pointerId,true);
    });
    for(const event of ['pointerup','pointercancel','lostpointercapture'])listen(callPass,event,e=>setPassInput(e.pointerId,false));
    listen(callPass,'keydown',e=>{if(e.code==='Space'||e.code==='Enter'){e.preventDefault();e.stopPropagation();setPassInput('button',true);}});
    listen(callPass,'keyup',e=>{if(e.code==='Space'||e.code==='Enter'){e.preventDefault();e.stopPropagation();setPassInput('button',false);}});
    listen(callPass,'blur',()=>setPassInput('button',false));
    const settings=button(stage,'⌨ Управление','Настройки управления');
    settings.classList.add('court-key-settings');settings.hidden=true;
    const overlay=make('div','court-key-overlay',stage);overlay.hidden=true;
    const panel=make('section','court-key-panel',overlay);
    panel.setAttribute('role','dialog');panel.setAttribute('aria-label','Управление');
    make('h3','',panel,'Управление');
    const close=button(panel,'×','Закрыть');close.classList.add('court-key-close');
    make('p','court-key-instructions',panel,'Нажмите на клавишу действия, затем выберите новую. При совпадении клавиши меняются местами.');
    const rows=make('div','court-key-rows',panel);
    make('p','court-key-note',panel,'Мышь: направление взгляда; с зажатой левой кнопкой — обзор вокруг игрока. В общем виде сохраняются жесты мышью.');
    const resetKeys=button(panel,'Восстановить по умолчанию','Восстановить клавиши');resetKeys.classList.add('court-key-reset');
    const touchGuide=make('p','court-touch-guide',panel,'Сенсорное управление: слева — движение; свайп по площадке — взгляд. Справа: центр — бросок (назад + бросок — стэпбэк), без мяча тап — блок, удержание — отбор. Верх — прыжок/подбор или запрос паса, слева — спин, справа — переводы (свайп вниз — за спиной). Низ — пас, двойной тап — пас за спиной, свайп влево/вправо — ложный пас; без мяча удержание — запрос паса.');
    panel.insertBefore(touchGuide,rows);
    let mapping=loadBindings(),editing=null,settingsOpen=false;
    const canonical=code=>bindings.find(([name])=>mapping[name]===code)?.[0]||null;
    function saveKeys(){try{localStorage.setItem(storageKey,JSON.stringify(mapping));}catch{}}
    function drawKeys(){
        rows.replaceChildren();
        for(const [code,label] of bindings){
            const row=make('div','court-key-row',rows);
            make('span','',row,label);
            const key=button(row,editing===code?'Нажмите…':keyName(mapping[code]),label+' — '+keyName(mapping[code]));
            key.setAttribute('aria-pressed',String(editing===code));
            key.onclick=()=>{editing=code;drawKeys();};
        }
    }
    function closeSettings(){
        settingsOpen=false;editing=null;overlay.hidden=true;
        canvas.focus({preventScroll:true});request();
    }
    listen(settings,'click',()=>{clear();settingsOpen=true;overlay.hidden=false;drawKeys();close.focus();});
    listen(close,'click',closeSettings);
    listen(overlay,'click',e=>{if(e.target===overlay)closeSettings();});
    listen(resetKeys,'click',()=>{mapping=defaults();editing=null;saveKeys();drawKeys();});
    const meter=make('div','court-meter',pad),marker=make('span','',meter);
    meter.hidden=true;
    const fire=(type,quality)=>{
        if(enabled&&player&&location.hash==='#game'){action(type,forward(yaw),pitch,quality);request();}
    };
    listen(steal,'click',()=>fire('steal'));listen(block,'click',()=>fire('block'));
    let charge=null,cursor=null,fakeSide=1;
    let primaryPress=null,defenseTimer=null,lowerPress=null,passTimer=null,topPress=null;
    let nextTransfer=0;
    const backHeld=()=>keys.has('back')||[...contacts.values()].includes('back');
    function tryMobileStepBack(){
        if(!primaryPress?.ball||primaryPress.used||!backHeld()||!player?.carrying||player.locked||player.performingFeint)return false;
        primaryPress.used=true;cancel();
        const {dir}=aimAtCursor(false);action('stepBack',dir,0,null);request();return true;
    }
    function clearMobile(){
        clearTimeout(defenseTimer);clearTimeout(passTimer);
        defenseTimer=passTimer=null;primaryPress=lowerPress=topPress=null;
    }
    function sendMobilePass(type,strength,aim){
        if(!player?.carrying||player.locked||player.performingFeint||!enabled)return;
        action(type,aim.dir,aim.elevation,null,strength);request();
    }
    function pressButton(b,fn){
        listen(b,'pointerdown',e=>{if(e.button!==0||!enabled||!mode||!player)return;e.preventDefault();b.setPointerCapture(e.pointerId);fn(e);request();});
    }
    function finishButton(b,fn){
        for(const event of ['pointerup','pointercancel','lostpointercapture'])listen(b,event,e=>fn(e,event==='pointerup'));
    }
    pressButton(topAction,e=>{
        if(topPress)return;
        const call=!player.carrying&&!player.underBasket&&passEnabled;
        topPress={id:e.pointerId,call};
        if(call)setPassInput(e.pointerId,true);else fire('jump');
    });
    finishButton(topAction,e=>{if(topPress?.id!==e.pointerId)return;setPassInput(e.pointerId,false);topPress=null;});
    pressButton(spinAction,()=>{
        if(player.carrying&&!player.locked&&!player.performingFeint)player.feint(player.side<0?-1:1);
    });
    pressButton(crossAction,e=>{
        // Tap cycles between legs and in front; a deliberate drag down goes behind the back.
        crossAction._press={id:e.pointerId,y:e.clientY};
    });
    finishButton(crossAction,(e,commit)=>{
        const start=crossAction._press;if(start?.id!==e.pointerId)return;crossAction._press=null;
        if(!commit||!player?.carrying||player.locked||player.performingFeint)return;
        const kind=e.clientY-start.y>18?4:nextTransfer++%2===0?2:3;
        player.feint((player.side<0?1:-1)*kind);request();
    });
    pressButton(passAction,e=>{
        if(lowerPress||charge||player.locked||player.performingFeint)return;
        const ball=player.carrying;
        const second=ball&&passTimer!==null;
        if(second){clearTimeout(passTimer);passTimer=null;}
        lowerPress={id:e.pointerId,x:e.clientX,ball,second,fake:false};
        if(!ball)setPassInput(e.pointerId,true);
        else if(!second){
            charge={id:e.pointerId,start:performance.now(),mobilePass:true};
            meter.dataset.kind='pass';meter.hidden=false;timing();
        }
    });
    listen(passAction,'pointermove',e=>{
        if(lowerPress?.id!==e.pointerId||!lowerPress.ball||lowerPress.fake)return;
        const dx=e.clientX-lowerPress.x;
        if(Math.abs(dx)>=20){lowerPress.fake=true;if(charge?.id===e.pointerId)cancel();fire('fakePass',dx<0?1:-1);}
    });
    finishButton(passAction,(e,commit)=>{
        const start=lowerPress;if(start?.id!==e.pointerId)return;lowerPress=null;
        setPassInput(e.pointerId,false);
        const charging=charge?.id===e.pointerId&&charge.mobilePass;
        const elapsed=charging?performance.now()-charge.start:0;
        const strength=elapsed<180 ? .48 : power();
        if(charging)cancel();
        if(!commit||!start.ball||start.fake||!player?.carrying||(!charging&&!start.second))return;
        if(Math.abs(e.clientX-start.x)>=20){fire('fakePass',e.clientX<start.x?1:-1);return;}
        const aim=aimPass(lens,null,player,players,strength,start.second);
        if(start.second){sendMobilePass('behindPass',strength,aim);return;}
        if(elapsed>=180){sendMobilePass('pass',strength,aim);return;}
        passTimer=setTimeout(()=>{passTimer=null;sendMobilePass('pass',strength,aim);},250);
    });
    const shotKeys=new Set();let combo=false;
    const tricks={KeyZ:-1,KeyX:2,KeyC:1,KeyV:3,KeyB:4};
    const power=()=>MathUtils.clamp((performance.now()-charge.start)/1250,0,1);
    // Intersect the actual screen ray with the receiver or rim depth. This
    // also compensates for the off-centre over-the-shoulder camera.
    function aimAtCursor(pass){
        const ahead=mode?forward(yaw):forward(player.heading);
        const cam=mode?lens:camera;
        const ring=player.basket(mode?ahead:null);
        if(pass&&cam)return aimPass(cam,cursor,player,players,power());
        const target=ring?.center;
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
        player.gather(charge.id==='AltLeft'||charge.mobilePass?0:elapsed);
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
    pressButton(primary,e=>{
        if(primaryPress||charge||player.locked||player.performingFeint)return;
        primaryPress={id:e.pointerId,ball:player.carrying,used:false};
        if(!player.carrying){
            if(player.nearDoor){primaryPress.used=true;fire('defend');return;}
            defenseTimer=setTimeout(()=>{
                if(primaryPress?.id===e.pointerId&&!primaryPress.used&&!player?.carrying){
                    primaryPress.used=true;fire('steal');
                }
            },320);
            return;
        }
        if(tryMobileStepBack())return;
        charge={id:e.pointerId,start:performance.now()};
        meter.dataset.kind='shot';meter.hidden=false;timing();request();
    });
    finishButton(primary,(e,commit)=>{
        if(primaryPress?.id!==e.pointerId)return;
        const p=primaryPress;primaryPress=null;
        clearTimeout(defenseTimer);defenseTimer=null;
        if(p.used){if(charge?.id===e.pointerId)cancel();return;}
        if(p.ball&&charge?.id===e.pointerId){
            if(commit&&player.carrying)releaseKey();else cancel();
        }else if(commit&&!p.ball&&!player.carrying)fire('block',1);
    });
    // Keyboard and assistive activation of focused buttons.
    listen(jump,'click',e=>{if(!e.pointerType&&e.detail===0)fire('jump');});
    listen(primary,'click',e=>{if(!e.pointerType&&e.detail===0&&!charge)fire(player.carrying?'shot':'block',player.carrying?undefined:1);});
    function score(balls,duel){
        points.hidden=!enabled||!mode&&duel.mode!=='team';
        if(points.hidden)return;
        const own=balls[player.id-1].score();
        const value=duel.mode==='team'?
            duel.teamScore.own+'  :  '+duel.teamScore.rival:
            duel.mode?own+'  :  '+balls[1].score():String(own);
        if(points.textContent!==value)points.textContent=value;
    }
    function clear(){
        clearPass();cancel();clearMobile();crossAction._press=null;contacts.clear();keys.clear();shotKeys.clear();combo=false;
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
    window.addEventListener('keydown',e=>{
        if(settingsOpen){
            if(e.code==='Escape'){e.preventDefault();e.stopPropagation();if(editing){editing=null;drawKeys();}else closeSettings();return;}
            if(editing){
                e.preventDefault();e.stopPropagation();
                if(e.repeat||!validKey(e.code))return;
                const previous=mapping[editing],other=canonical(e.code);
                if(other&&other!==editing)mapping[other]=previous;
                mapping[editing]=e.code;editing=null;saveKeys();drawKeys();
            }
            return;
        }
        const code=canonical(e.code);
        if(!enabled||location.hash!=='#game'||e.ctrlKey||e.metaKey||e.target.closest?.('input,textarea,select,[contenteditable]'))return;
        if(e.code==='Escape'||e.code==='Tab'){clear();return;}
        if(code==='KeyG'){
            e.preventDefault();e.stopPropagation();
            if(!e.repeat)setPassInput('key',true);
            return;
        }
        if(!mode&&directions[code]&&e.target.closest?.('.app-court-ball-target')){
            e.preventDefault();e.stopPropagation();
            player.overheadMove?.(directions[code]);request();return;
        }
        if(mode&&(directions[code]||code==='ShiftLeft')){
            keys.add(directions[code]||'walk');e.preventDefault();e.stopPropagation();request();return;
        }
        if(e.target.closest?.('button:not(.app-court-ball-target)')||e.defaultPrevented)return;
        if(code||e.target.closest?.('.app-court-ball-target'))e.stopPropagation();
        if(code==='Space'||code==='AltLeft'){
            e.preventDefault();
            if(e.repeat)return;
            shotKeys.add(code);
            if(shotKeys.has('AltLeft')&&shotKeys.has('Space')){
                if(!combo&&player.carrying&&!player.locked&&!player.performingFeint){
                    const {dir}=aimAtCursor(false);
                    cancel();combo=true;action('stepBack',dir,0,null);request();
                }
                return;
            }
            if(combo||player.locked||player.performingFeint||charge)return;
            if(!player.carrying){
                if(code==='Space')fire('defend');
                return;
            }
            charge={id:code,start:performance.now()};
            meter.dataset.kind=code==='Space'?'shot':'pass';
            meter.hidden=pad.hidden=false;
            timing();request();return;
        }
        if(e.repeat||charge)return;
        if(code==='KeyF'){
            e.preventDefault();
            const side=keys.has('left')?1:keys.has('right')?-1:fakeSide;
            fakeSide=-side;fire('fakePass',side);
        }else if(tricks[code]){
            e.preventDefault();player.feint(tricks[code]);request();
        }else if(['KeyE','KeyQ','KeyR'].includes(code)){
            e.preventDefault();fire(code==='KeyR'?'jump':code==='KeyE'?'steal':'block');
        }
    },{signal:abort.signal,capture:true});
    listen(window,'keyup',e=>{
        const code=canonical(e.code);
        if(code==='KeyG'){setPassInput('key',false);e.preventDefault?.();}
        keys.delete(code==='ShiftLeft'?'walk':directions[code]);
        shotKeys.delete(code);
        if(combo&&(code==='Space'||code==='AltLeft')){
            if(!shotKeys.size)combo=false;
            e.preventDefault?.();request();return;
        }
        if(charge&&charge.id===code){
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
        if(!enabled||settingsOpen||!mode||drag||e.button!==0)return;
        canvas.setPointerCapture(e.pointerId);drag={id:e.pointerId,x:e.clientX,y:e.clientY,startX:e.clientX,startY:e.clientY,travel:0};
    });
    listen(canvas,'pointermove',e=>{
        const held=!!drag&&drag.id===e.pointerId;
        const mouse=e.pointerType==='mouse';
        if(!enabled||settingsOpen||(!held&&!mouse))return;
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
            yaw-=dx*scale;pitch=MathUtils.clamp(pitch-dy*scale,mode===1?-.62:-1.15,mode===1?1.40:1.08);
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
    function tick(dt,opponent,teammate=false,seatAction=null){
        seatButton.hidden=!enabled||settingsOpen||!seatAction;
        if(seatAction)seatButton.textContent=seatAction==='stand'?'Встать':'Сесть на скамейку';
        passEnabled=!!teammate&&enabled&&!settingsOpen;
        if(!passEnabled&&passInputs.size)clearPass();
        callPass.hidden=!!mode||!passEnabled||player?.carrying;
        if(!enabled||settingsOpen)return false;
        if(player.seated){if(charge)cancel();clearPass();clearMobile();pad.hidden=true;return false;}
        const defense=!!opponent&&!player.carrying;
        steal.hidden=!!mode||!defense;
        block.hidden=!!mode||!defense;
        if(charge){
            if(!player.carrying||player.locked)cancel();
            else timing();
        }
        const icon=player.nearDoor?'🚪':player.carrying?'◎':'✋';
        if(primary.textContent!==icon){
            primary.textContent=icon;
            primary.setAttribute('aria-label',player.nearDoor?'Открыть или закрыть дверь':player.carrying?'Бросок; назад + бросок — стэпбэк':'Тап — блок; удерживать — отбор');
        }
        primary.disabled=!player.carrying&&!opponent&&!player.nearDoor;
        topAction.textContent=!player.carrying&&!player.underBasket&&passEnabled?'✋':'↑';
        topAction.setAttribute('aria-label',topAction.textContent==='✋'?'Запросить пас (удерживать)':'Прыжок / подбор');
        spinAction.disabled=crossAction.disabled=!player.carrying;
        passAction.textContent=player.carrying?'➤':'✋';passAction.disabled=!player.carrying&&!passEnabled;
        passAction.setAttribute('aria-label',player.carrying?'Пас; двойной тап — за спиной; свайп — ложный пас':'Запросить пас (удерживать)');
        pad.hidden=!mode&&!defense&&!charge&&callPass.hidden;
        if(cursor&&typeof charge?.id==='string'){
            reticle.style.left=(cursor.x+1)*50+'%';
            reticle.style.top=(1-cursor.y)*50+'%';
        }
        if(!mode)return !!charge||passInputs.size>0;
        const held=new Set([...contacts.values(),...keys]);
        const axis=(a,b)=>Number(held.has(a))-Number(held.has(b));

        yaw=Math.atan2(Math.sin(yaw),Math.cos(yaw));
        const dir=forward(yaw);
        const motion=dir.clone().multiplyScalar(axis('forward','back'))
            .addScaledVector(new Vector3(-dir.z,0,dir.x),axis('right','left')).normalize();
        player.steer(motion,dir,dt,held.has('walk'));
        const ring=mode===1&&player.carrying?player.basket(dir):null;
        const range=ring?Math.max(.5,ring.center.clone().sub(player.feet).dot(dir)):3.5;
        focus+=(range-focus)*(1-Math.exp(-dt*10));
        return !!charge||passInputs.size>0||held.size>0||Math.abs(focus-range)>.01;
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
            const center=player.feet.clone().setY(player.height*.55+player.lift-(player.seatDrop??0)*.55);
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
            // Upward aim takes priority over full-body framing. Never clamp
            // the stored look direction based on the projected feet.
            if(distance<1.6)dir.copy(player.feet).sub(pos).setY(0).normalize();
        }else{
            pos.y=player.height-.12;
            pos.addScaledVector(dir,.09);
        }
        pos.y+=player.lift*(mode===1?.36:1)-(player.seatDrop??0);
        lens.lookAt(pos.clone().add(dir).setY(pos.y+Math.tan(pitch)));
        lens.updateMatrixWorld();
        return lens;
    }
    root.dataset.courtView="0";picker.hidden=pad.hidden=true;
    return {tick,frame,score,get mode(){return mode;},rebuild(cfg){bounds=cfg;},
        assign(next,remote=false){
            picker.options[0].disabled=remote;
            if(player!==next){change(0);player=next;if(remote&&next)change(1);}
            enabled=!!next;picker.hidden=settings.hidden=!enabled;
            if(!enabled&&settingsOpen)closeSettings();
            if(!enabled){seatButton.hidden=true;pad.hidden=true;passEnabled=false;callPass.hidden=true;clearPass();}
        },
        dispose(){clear();abort.abort();picker.remove();pad.remove();points.remove();seatButton.remove();settings.remove();overlay.remove();delete root.dataset.courtView;}
    };
}
