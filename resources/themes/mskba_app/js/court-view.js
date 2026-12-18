import {mountCourtDesk} from './court-desk.js';
import {aimedLeaflet,createLeafletReader} from './court-leaflets.js';
import {createStatisticDialog} from './court-statistic-dialog.js';
import {isCourtGameActive,courtViewFromHash,setCourtViewHash} from './court-game-url.js';
import {PerspectiveCamera, Vector3, MathUtils, Raycaster} from 'three';
import {passElevation,passSpeed} from './court-game-rules.js';

// The reticle chooses a ray. Nearby bodies provide depth only, never a
// replacement direction. Otherwise aim at the first floor contact.
export function aimPass(camera,cursor,player,players,strength){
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
        const ahead=direction.clone().setY(0).normalize();
        if(player.roomAim?.(ahead,origin))return {dir:ahead,elevation:MathUtils.clamp(Math.asin(direction.y),-.65,1.20)};
    }
    if(strength>.70){
        // Keep the intended world point through the wind-up. With no visible
        // receiver the same direction is used, at the range set by the force.
        const ahead=direction.clone().setY(0).normalize();
        if(!ahead.lengthSq())ahead.set(Math.sin(player.heading),0,Math.cos(player.heading));
        const from=player.feet;
        const maxRange=passSpeed(strength)**2/9.81*Math.sin(1.08);
        let point;
        if(Number.isFinite(depth)){
            point=caster.ray.at(depth,new Vector3());
            point.y=MathUtils.clamp(point.y,.85,1.75);
        }else{
            const plane=direction.y<-.015?(1.22-origin.y)/direction.y:Infinity;
            const candidate=Number.isFinite(plane)&&plane>0?caster.ray.at(plane,new Vector3()):null;
            const delta=candidate?.clone().sub(from).setY(0);
            point=delta&&delta.dot(ahead)>3?candidate:from.clone().addScaledVector(ahead,maxRange).setY(1.22);
        }
        let offset=point.clone().sub(from).setY(0);
        if(offset.dot(ahead)<.8){point=from.clone().addScaledVector(ahead,maxRange).setY(1.22);offset=point.clone().sub(from).setY(0);}
        return {dir:offset.normalize(),elevation:null,target:point};
    }
    if(!Number.isFinite(depth)){
        const floor=direction.y<-.01?(.12-origin.y)/direction.y:Infinity;
        depth=Math.min(floor,origin.distanceTo(player.feet)+12);
    }
    const offset=caster.ray.at(depth,new Vector3()).sub(player.feet);
    const rise=offset.y-player.height*(strength>.70?.90:.68)-player.lift;
    offset.y=0;
    const range=offset.length();
    const dir=range>.5?offset.normalize():direction.clone().setY(0).normalize();
    return {dir,elevation:passElevation(Math.max(.12,range-(strength>.70?.57:.42)),rise,strength)};
}

const directions={ArrowUp:'forward',ArrowDown:'back',ArrowLeft:'left',ArrowRight:'right',
    KeyW:'forward',KeyS:'back',KeyA:'left',KeyD:'right'};
const labels=['Общий вид','Со спины','От первого лица'];
const bindings=[
    ['KeyW','Вперёд'],['KeyS','Назад'],['KeyA','Влево'],['KeyD','Вправо'],
    ['ArrowUp','Вперёд (доп.)'],['ArrowDown','Назад (доп.)'],['ArrowLeft','Влево (доп.)'],['ArrowRight','Вправо (доп.)'],
    ['ShiftLeft','Шаг'],['Shot','Бросок / защита'],['Pass','Пас / толчок (с броском — стэпбэк)'],['KeyR','Прыжок / подбор'],
    ['KeyE','Отбор'],['KeyQ','Блок'],['KeyF','Ложный пас'],['KeyG','Запросить пас (удерживать)'],
    ['KeyZ','Пас за спиной'],['KeyX','Между ног'],['KeyV','Перед собой'],['KeyB','Перевод за спиной'],
];
const defaults=()=>Object.fromEntries(bindings.map(([code])=>[code,code==='Shot'?'KeyP':code==='Pass'?'Space':code]));
const storageKey='mskba:court-controls:v1';
const validKey=code=>/^(Key[A-Z]|Digit[0-9]|Arrow(Up|Down|Left|Right)|Space|Shift(Left|Right)|Enter|Numpad[0-9])$/.test(code);
const keyName=code=>({Space:'Пробел',AltLeft:'Alt',AltRight:'Alt (прав.)',ShiftLeft:'Shift',ShiftRight:'Shift (прав.)',ArrowUp:'↑',ArrowDown:'↓',ArrowLeft:'←',ArrowRight:'→'}[code]||code.replace(/^Key|^Digit/,''));
function loadBindings(){
    const result=defaults();
    try{
        const saved=JSON.parse(localStorage.getItem(storageKey)||'{}');
        // Old profiles used default physical keys as action IDs.
        if(!saved.Shot&&!saved.Pass&&(saved.Space&&saved.Space!=='Space'||saved.KeyP&&saved.KeyP!=='KeyP')){
            saved.Shot=saved.Space??'Space';saved.Pass=saved.KeyP??'KeyP';
        }
        for(const [code] of bindings)if(typeof saved[code]==='string'&&validKey(saved[code]))result[code]=saved[code];
        // Preserve old custom bindings if G was already assigned to another action.
        if(!saved.KeyG&&Object.entries(result).some(([code,key])=>code!=='KeyG'&&key==='KeyG')){
            result.KeyG=['KeyT','KeyH','KeyY','KeyU','KeyI','KeyJ','KeyK','KeyL','Digit0'].find(key=>!Object.values(result).includes(key))||'KeyG';
        }
        if(new Set(Object.values(result)).size!==bindings.length)return defaults();
    }catch{}
    return result;
}

const wrapAngle=a=>Math.atan2(Math.sin(a),Math.cos(a));
const forward=yaw=>new Vector3(Math.sin(yaw),0,Math.cos(yaw));

// The original orthographic camera stays untouched, including its orbit pivot.
export function createCourtView({stage,root,viewerGender,onDecision,orbit,request,camera,onGameplay=()=>{},toggleMenu=()=>{},closeMenu=()=>false,menuOpen=()=>false,attention=()=>{},scene,getLeaflets=()=>[]},action,getBot,botMenu,players=[]){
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
    const inboundStatus=make('output','court-inbound-status',stage);inboundStatus.hidden=true;inboundStatus.setAttribute('aria-live','polite');
    const timeoutStatus=make('output','court-timeout-status',stage);timeoutStatus.hidden=true;timeoutStatus.setAttribute('role','timer');
    const energyButton=make('button','app-court-live-button court-energy-action',stage,'100%');
    energyButton.type='button';energyButton.hidden=true;
    listen(energyButton,'click',()=>{if(player){clear();action('rest');request();}});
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
        const nativeTouch='ontouchstart' in window;
        names.forEach((name,i)=>{
            const b=button(parent,['↑','←','→','↓'][i],labels[i]);
            function hold(id){
                contacts.set(id,name);
                if(name==='back')tryMobileStepBack();
                request();
            }
            // Touch events stay targeted at the original button even when a
            // second finger pans the camera and pointer capture is lost.
            if(nativeTouch){
                listen(b,'touchstart',e=>{
                    for(const touch of e.changedTouches)hold('touch:'+touch.identifier);
                });
                const release=e=>{
                    for(const touch of e.changedTouches)contacts.delete('touch:'+touch.identifier);
                    request();
                };
                listen(b,'touchend',release);
                listen(b,'touchcancel',release);
            }
            listen(b,'pointerdown',e=>{
                if(nativeTouch&&e.pointerType==='touch')return;
                e.preventDefault();b.setPointerCapture(e.pointerId);hold(e.pointerId);
            });
            const up=e=>{if(contacts.delete(e.pointerId))request();};
            for(const event of ['pointerup','pointercancel','lostpointercapture'])listen(b,event,up);
        });
    }
    arrows(move,['forward','left','right','back'],['Вперёд','Шаг влево','Шаг вправо','Назад']);
    // The right pad is an action cluster. Swipe the court itself to look around.
    const topAction=button(turn,'↑','Прыжок / подбор / запрос паса');
    const spinAction=button(turn,'⇆','Пас за спиной в сторону свободной руки');
    const crossAction=button(turn,'⇄','Перевод мяча');
    const passAction=button(turn,'➤','Пас / свайп — ложный пас');
    topAction.classList.add('court-context-action');spinAction.classList.add('court-context-action');
    crossAction.classList.add('court-context-action');passAction.classList.add('court-context-action');
    const jump=button(move,'⋯','Контекстные действия (Alt)'),primary=button(turn,'◎','Бросок');
    jump.disabled=true;jump.classList.add('court-interact-action');
    let contextTarget=null,contextSeat=null,contextLight=null,contextLeaflet=null,contextDoor=null,readCamera=null;
    const desk=root?.courtVisit?mountCourtDesk(root,root.dataset.courtGameId):null;
    let lookChanged=false,previousAim=null,attending=null,attentionLeft=0,nearDelay=0;
    const statisticDialog=createStatisticDialog(stage,request,{visit:root?.courtVisit,viewerGender,onDecision});
    const leafletReader=createLeafletReader(stage,scene,request,()=>finishReading(true));
    function startReading(sheet){
        if(!player||player.carrying||player.locked||player.jumping)return false;
        const previous={mode,yaw,pitch};
        change(2);
        if(!leafletReader.open(sheet,player)){change(previous.mode);yaw=previous.yaw;pitch=previous.pitch;return false;}
        root?.courtVisit?.action('flyer',sheet.item.kind==='event'?Number(sheet.item.id):undefined);
        readCamera=previous;
        const dir=sheet.edge.clone().sub(player.feet);
        yaw=Math.atan2(dir.x,dir.z);pitch=-.42;request();return true;
    }
    function finishReading(restore){
        if(!leafletReader.active)return false;
        root?.courtVisit?.action('put');
        const previous=readCamera;readCamera=null;leafletReader.close();
        if(restore&&previous){change(previous.mode);yaw=previous.yaw;pitch=previous.pitch;}
        request();return true;
    }
    const contextOverlay=make('div','court-key-overlay court-interact-overlay',stage);contextOverlay.hidden=true;
    const contextPanel=make('section','court-key-panel',contextOverlay);contextPanel.setAttribute('role','dialog');contextPanel.setAttribute('aria-label','Контекстные действия');
    function closeContext(){if(contextOverlay.hidden)return false;contextOverlay.hidden=true;canvas.focus({preventScroll:true});request();return true;}
    function contextActions(){
        const result=[];
        if(contextLeaflet){const sheet=contextLeaflet;return [{label:'Прочитать листовку',run:()=>startReading(sheet)}];}
        if(contextLight){const light=contextLight;return [{label:light.enabled?'Выключить свет':'Включить свет',run:()=>{player?.toggleRoomLight(light);request();}}];}
        if(contextDoor){const door=contextDoor;return [{label:'Открыть дверь',run:()=>player?.openDoor(door)}];}
        if(contextTarget?.statistic){const speaker=contextTarget,label=speaker.context==='advertising'?'Спросить о рекламе':'Спросить о мероприятии';result.push({label:desk?'Поговорить со статистом':label,run:()=>desk?desk.open({name:speaker.name,topic:label,announcement:main=>statisticDialog.open(speaker.name,main),resetAnnouncement:statisticDialog.close,onClose:statisticDialog.close}):statisticDialog.open(speaker.name)});}
        else if(contextTarget){const id=contextTarget.id;result.push({label:'Игрок · взаимодействие',run:()=>botMenu(id)});}
        if(contextSeat)result.push({label:contextSeat==='stand'?'Встать':'Сесть на скамейку',run:()=>fire('seat')});
        return result;
    }
    function interact(){
        if(leafletReader.active||!enabled||menuOpen()||settingsOpen||timeoutInput)return false;
        const list=contextActions();if(!list.length)return false;
        if(list.length===1&&!contextDoor){list[0].run();return true;}
        clear();contextPanel.replaceChildren();make('h3','',contextPanel,'Действия');
        for(const item of list){const b=button(contextPanel,item.label,item.label);b.addEventListener('click',()=>{closeContext();item.run();});}
        const b=button(contextPanel,'Закрыть','Закрыть');b.addEventListener('click',closeContext);
        contextOverlay.hidden=false;request();return true;
    }
    listen(contextOverlay,'click',e=>{if(e.target===contextOverlay)closeContext();});
    const contextRay=new Raycaster();
    function aimedBot(point=null){
        if(!mode||!player||inspection||player.carrying||player.locked&&!player.seated)return null;
        contextRay.setFromCamera(point??{x:0,y:0},lens);
        const ray=contextRay.ray,ranked=[];
        for(const bot of getBot()??[]){
            if(!bot||bot.id===player.id)continue;
            const delta=player.feet.clone().sub(bot.feet).setY(0),distance=delta.length();
            if(distance>3||distance<.05)continue;
            if(delta.normalize().dot(forward(bot.heading??0))<-.15)continue;
            const lo=bot.feet.clone().setY((bot.lift??0)+bot.height*.52),hi=bot.feet.clone().setY((bot.lift??0)+bot.height*1.04);
            const hit=new Vector3();
            if(ray.distanceSqToSegment(lo,hi,hit)>.30**2||hit.clone().sub(ray.origin).dot(ray.direction)<0)continue;
            ranked.push({bot,distance:ray.origin.distanceToSquared(hit)});
        }
        return ranked.sort((a,b)=>a.distance-b.distance)[0]?.bot??null;
    }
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
    make('p','court-key-note',panel,'С мячом ЛКМ — бросок, пробел по умолчанию — пас. Удерживайте для выбора силы, отпустите для выполнения. ЛКМ + пас — стэпбэк. Без мяча ЛКМ — взаимодействие. В близких видах мышь меняет направление взгляда, ПКМ с движением — обзор вокруг игрока. Tab — меню, Alt — контекстное действие, Esc — отмена или выход.');
    const resetKeys=button(panel,'Восстановить по умолчанию','Восстановить клавиши');resetKeys.classList.add('court-key-reset');
    const touchGuide=make('p','court-touch-guide',panel,'Сенсорное управление: слева — движение, центр — контекстные действия; свайп по площадке — взгляд. Справа: центр — бросок (назад + бросок — стэпбэк), без мяча тап — блок, удержание — отбор. Верх — прыжок/подбор или запрос паса, слева — пас за спиной в сторону свободной руки, справа — переводы (свайп вниз — за спиной). Низ — пас, свайп влево/вправо — ложный пас; без мяча удержание — запрос паса.');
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
        if(!leafletReader.active&&enabled&&player&&isCourtGameActive()){action(type,forward(yaw),pitch,quality);request();}
    };
    listen(steal,'click',()=>fire('steal'));listen(block,'click',()=>fire('block'));
    let charge=null,cursor=null,fakeSide=1;
    let primaryPress=null,defenseTimer=null,lowerPress=null,topPress=null;
    let nextTransfer=0;
    const backHeld=()=>keys.has('back')||[...contacts.values()].includes('back');
    function tryMobileStepBack(){
        if(!primaryPress?.ball||primaryPress.used||!backHeld()||!player?.carrying||player.locked||player.performingFeint)return false;
        primaryPress.used=true;cancel();
        const {dir}=aimAtCursor(false);action('stepBack',dir,0,null);request();return true;
    }
    function clearMobile(){
        clearTimeout(defenseTimer);
        defenseTimer=null;primaryPress=lowerPress=topPress=null;
    }
    function sendMobilePass(type,strength,aim){
        if(!player?.carrying||player.locked||player.performingFeint||!enabled)return;
        action(type,aim.dir,aim.elevation,null,strength,aim.target);request();
    }
    function pressButton(b,fn){
        listen(b,'pointerdown',e=>{if(e.button!==0||!enabled||!mode||!player||player.seated||menuOpen()||!contextOverlay.hidden)return;e.preventDefault();b.setPointerCapture(e.pointerId);fn(e);request();});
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
    pressButton(spinAction,e=>{spinAction._press={id:e.pointerId};});
    finishButton(spinAction,(e,commit)=>{
        const start=spinAction._press;if(start?.id!==e.pointerId)return;spinAction._press=null;
        if(!commit||!player?.carrying||player.locked||player.performingFeint)return;
        fire('directedBehindPass');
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
        lowerPress={id:e.pointerId,x:e.clientX,ball,fake:false};
        charge={id:e.pointerId,start:performance.now(),mobilePass:true,shove:!ball};
        meter.dataset.kind=ball?'pass':'push';meter.hidden=false;timing();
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
        if(commit&&!start.ball&&charging&&!player?.carrying){
            action('push',forward(mode?yaw:player.heading),0,null,elapsed<180?.12:strength);request();return;
        }
        if(!commit||!start.ball||start.fake||!player?.carrying||!charging)return;
        if(Math.abs(e.clientX-start.x)>=20){fire('fakePass',e.clientX<start.x?1:-1);return;}
        sendMobilePass('pass',strength,aimPass(lens,null,player,players,strength));
    });
    const shotKeys=new Set();let combo=false;
    const tricks={KeyX:2,KeyV:3,KeyB:4};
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
        if(charge.drive){player.setRunningFinishPower(MathUtils.clamp((performance.now()-charge.start)/600,0,1));cancel();return;}
        const pass=charge.id==='Pass';
        const {dir,elevation,error,target}=aimAtCursor(pass);
        const strength=power();
        const quality=timing(error);
        cancel();
        if(pass&&!player.carrying&&enabled&&isCourtGameActive()){
            action('push',dir,0,null,strength);request();return;
        }
        if(player.carrying&&enabled&&isCourtGameActive()){
            action(pass?'pass':'shot',dir,elevation,quality,strength,target);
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
        if(charge.drive){
            const strength=MathUtils.clamp(elapsed/.60,0,1);
            player.setRunningFinishPower(strength);marker.style.left=(strength*100)+'%';return strength;
        }
        if(player.carrying)player.gather(charge.id==='Pass'||charge.mobilePass?0:elapsed);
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
    listen(jump,'click',e=>{e.preventDefault();interact();});
    pressButton(primary,e=>{
        if(primaryPress||charge||player.locked||player.performingFeint)return;
        primaryPress={id:e.pointerId,ball:player.carrying,used:false};
        if(!player.carrying){
            defenseTimer=setTimeout(()=>{
                if(primaryPress?.id===e.pointerId&&!primaryPress.used&&!player?.carrying){
                    primaryPress.used=true;fire('steal');
                }
            },320);
            return;
        }
        if(tryMobileStepBack())return;
        charge={id:e.pointerId,start:performance.now(),drive:!!action('drive-start')};
        meter.dataset.kind='shot';meter.hidden=false;timing();request();
    });
    finishButton(primary,(e,commit)=>{
        if(primaryPress?.id!==e.pointerId)return;
        const p=primaryPress;primaryPress=null;
        clearTimeout(defenseTimer);defenseTimer=null;
        if(p.used){if(charge?.id===e.pointerId)cancel();return;}
        if(p.ball&&charge?.id===e.pointerId){
            if(commit&&(player.carrying||charge.drive))releaseKey();else cancel();
        }else if(commit&&!p.ball&&!player.carrying)fire('block',1);
    });
    // Keyboard and assistive activation of focused buttons.
    listen(primary,'click',e=>{if(!e.pointerType&&e.detail===0&&!charge)fire(player.carrying?'shot':'block',player.carrying?undefined:1);});
    function score(balls,duel){
        points.hidden=!enabled||!mode&&duel.mode!=='team';
        const inbound=duel.inbound,timeout=duel.timeout;
        timeoutStatus.hidden=!enabled||!timeout;
        if(timeout&&!timeoutStatus.hidden){
            const n=Math.ceil(timeout.remaining),label=timeout.pending?'Тайм-аут · '+timeout.name+' · завершение броска':'Тайм-аут · '+timeout.name+' · '+Math.floor(n/60)+':'+String(n%60).padStart(2,'0');
            if(timeoutStatus.textContent!==label)timeoutStatus.textContent=label;
        }
        inboundStatus.hidden=points.hidden||!inbound||!!timeout;
        if(inbound&&!inboundStatus.hidden){
            const label=inbound.phase==='flight'?'Ввод мяча · пас в полёте':inbound.id===player?.id?'Ваш ввод · '+(inbound.phase==='ready'?'выполните пас':'за лицевую линию'):'Ввод из-за лицевой · '+(inbound.team==='own'?'наша команда':'соперники');
            if(inboundStatus.textContent!==label)inboundStatus.textContent=label;
        }
        if(points.hidden)return;
        const own=balls[player.id-1].score();
        const value=duel.mode==='team'?
            (duel.teamNames?.own??'Моя команда')+' '+duel.teamScore.own+' : '+duel.teamScore.rival+' '+(duel.teamNames?.rival??'Соперники'):
            duel.mode?own+'  :  '+balls[1].score():String(own);
        if(points.textContent!==value)points.textContent=value;
    }
    function clear(){
        finishReading(true);desk?.close();statisticDialog.close();clearPass();cancel();clearMobile();crossAction._press=null;contacts.clear();keys.clear();shotKeys.clear();combo=false;
        const id=drag?.id;
        drag=null;resetInspection();
        if(id!=null&&canvas.hasPointerCapture(id))canvas.releasePointerCapture(id);
        cursor=null;contextDoor=contextLight=contextLeaflet=null;if(mode)player?.stop();
    }
    function change(next){
        finishReading(false);
        if(!next&&mode)player?.leaveInterior?.();
        clear();player?.eyes(false);
        if(next&&!mode&&player)yaw=player.heading;
        focus=3.5;mode=next;pitch=mode===2?-.23:-.19;
        picker.value=String(mode);root.dataset.courtView=String(mode);
        player?.eyes(mode===2);
        points.hidden=true;pad.hidden=!mode;turn.hidden=!mode;
        orbit.enabled=!mode;canvas.style.touchAction=mode?'none':'pan-y';
        if(mode&&player){player.stop();orbit.enabled=false;canvas.focus({preventScroll:true});}
        request();
    }
    listen(picker,'change',()=>{change(Number(picker.value));setCourtViewHash(mode);canvas.focus({preventScroll:true});});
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
        if(!enabled||!isCourtGameActive()||e.ctrlKey||e.metaKey)return;
        if(e.code!=='Escape'&&e.target.closest?.('input,textarea,select,[contenteditable]'))return;
        if(leafletReader.active){if(e.code==='Escape'){e.preventDefault();e.stopPropagation();finishReading(true);}else if(!e.target.closest?.('button,select,input')){e.preventDefault();e.stopPropagation();}return;}
        if(e.code==='Escape'){e.preventDefault();e.stopPropagation();const aiming=!!charge||!!inspection;clear();if(!aiming&&!closeContext()&&!closeMenu())root.closest('dialog[open]')?.close();return;}
        if(e.code==='Tab'){e.preventDefault();e.stopPropagation();if(!e.repeat){clear();closeContext();toggleMenu();}return;}
        if(e.code==='AltLeft'||e.code==='AltRight'){e.preventDefault();e.stopPropagation();if(!e.repeat&&!menuOpen())interact();return;}
        if(menuOpen()||!contextOverlay.hidden)return;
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
        if(code==='Shot'||code==='Pass'){
            e.preventDefault();
            if(!e.repeat)beginDesktop(code);
            return;
        }
        if(e.repeat||charge)return;
        if(code==='KeyF'){
            e.preventDefault();
            const side=keys.has('left')?1:keys.has('right')?-1:fakeSide;
            fakeSide=-side;fire('fakePass',side);
        }else if(code==='KeyZ'){
            e.preventDefault();fire('directedBehindPass');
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
        if(code==='Shot'||code==='Pass'){
            if(shotKeys.has(code))e.preventDefault();
            endDesktop(code,true);
        }
        request();
    });
    function beginDesktop(id){
        if(shotKeys.has(id))return;
        shotKeys.add(id);
        const pass=id==='Pass';
        if(combo||player.locked||player.performingFeint||player.entering||timeoutInput)return;
        if(charge){
            if(player.carrying&&!charge.drive&&shotKeys.has(charge.id)&&pass!==(charge.id==='Pass')){
                const {dir}=aimAtCursor(false);
                cancel();combo=true;action('stepBack',dir,0,null);request();
            }
            return;
        }
        if(!player.carrying&&!pass){fire('defend');return;}
        charge={id,start:performance.now(),shove:!player.carrying,drive:!pass&&!!action('drive-start')};
        meter.dataset.kind=pass?(charge.shove?'push':'pass'):'shot';
        meter.hidden=pad.hidden=false;
        timing();request();
    }
    function endDesktop(id,commit){
        shotKeys.delete(id);
        if(!shotKeys.size)combo=false;
        if(charge?.id!==id)return;
        if(commit&&enabled&&!menuOpen()&&!settingsOpen&&contextOverlay.hidden&&!timeoutInput&&
            (charge.drive||charge.shove!==!!player.carrying))releaseKey();
        else cancel();
    }
    function pointCursor(e){
        const rect=canvas.getBoundingClientRect();
        cursor={x:2*(e.clientX-rect.left)/rect.width-1,y:1-2*(e.clientY-rect.top)/rect.height};
    }
    listen(stage,'pointermove',e=>{
        if(mode||!enabled||e.pointerType!=='mouse'||e.target===canvas)return;
        const rect=canvas.getBoundingClientRect();
        cursor={x:2*(e.clientX-rect.left)/rect.width-1,y:1-2*(e.clientY-rect.top)/rect.height};
    });
    // Capture before OrbitControls in overview. Touch gestures keep their own controls.
    canvas.addEventListener('pointerdown',e=>{
        if(leafletReader.active||!enabled||settingsOpen||menuOpen()||!contextOverlay.hidden||drag||timeoutInput||player?.entering)return;
        const mouse=e.pointerType==='mouse';
        const shot=mouse&&e.button===0&&player?.carrying&&isCourtGameActive();
        if(!shot&&(!mode||e.button!==0&&!(mouse&&e.button===2)))return;
        if(shot){e.preventDefault();e.stopImmediatePropagation();canvas.focus({preventScroll:true});}
        canvas.setPointerCapture(e.pointerId);
        drag={id:e.pointerId,x:e.clientX,y:e.clientY,startX:e.clientX,startY:e.clientY,travel:0,shot,button:e.button};
        if(shot){
            if(!charge)pointCursor(e);
            beginDesktop('MouseShot');
        }
    },{capture:true,signal:abort.signal});
    listen(canvas,'contextmenu',e=>{if(enabled&&mode)e.preventDefault();});
    listen(canvas,'pointermove',e=>{
        const held=!!drag&&drag.id===e.pointerId;
        const mouse=e.pointerType==='mouse';
        if(desk?.active||leafletReader.active||!enabled||settingsOpen||menuOpen()||!contextOverlay.hidden||(!held&&!mouse))return;
        if(mouse&&(held?drag.shot:!mode||charge)){
            if(!Number.isFinite(e.clientX))return;
            pointCursor(e);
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
            if(Math.abs(dx)+Math.abs(dy)>.5)lookChanged=true;
            yaw-=dx*scale;pitch=MathUtils.clamp(pitch-dy*scale,mode===1?-.62:-Math.PI*80/180,mode===1?1.40:Math.PI/3);
        }
        request();
    });
    function end(e){
        if(!drag||drag.id!==e.pointerId)return;
        if(drag.shot){
            drag=null;
            if(charge?.id==='MouseShot')pointCursor(e);
            endDesktop('MouseShot',e.button===0);
            return;
        }
        const tap=drag.button===0&&!drag.orbit&&drag.travel<7;
        drag=null;
        if(inspection){resetInspection();request();}
        if(!mode||!tap)return;
        // A short primary mouse click invokes the same contextual action as Alt.
        // Drag-to-orbit and mobile tap-to-select retain their previous behavior.
        const mouse=e.pointerType==='mouse'&&e.button===0;
        if(mouse&&(contextTarget||contextLight||contextLeaflet||contextDoor||contextSeat)&&interact())return;
        const rect=canvas.getBoundingClientRect();
        const point={x:2*(e.clientX-rect.left)/rect.width-1,y:1-2*(e.clientY-rect.top)/rect.height};
        const bot=aimedBot(point);
        if(bot){contextTarget=bot;attention(bot.id,player.feet);if(mouse)interact();request();}

    }
    listen(canvas,'pointerup',end);
    for(const event of ['pointercancel','lostpointercapture'])listen(canvas,event,e=>{if(drag?.id===e.pointerId){if(drag.shot)endDesktop('MouseShot',false);drag=null;resetInspection();request();}});
    let timeoutInput=false;
    function tick(dt,opponent,teammate=false,seatAction=null,timeout=false,deferInput=false){
        if(leafletReader.active){
            if(!enabled||!player||player.carrying||player.locked||player.jumping||timeout||menuOpen()||!getLeaflets().length)finishReading(true);
            else{picker.disabled=true;energyButton.hidden=seatButton.hidden=pad.hidden=callPass.hidden=true;attention(null);leafletReader.tick(dt);return true;}
        }
        picker.disabled=!!player?.entering;
        if(player?.entering){statisticDialog.close();attention(null);energyButton.hidden=seatButton.hidden=pad.hidden=callPass.hidden=true;return true;}
        if(timeout){
            if(!timeoutInput){clear();timeoutInput=true;}
            contextTarget=contextSeat=contextLight=contextDoor=null;attention(null);jump.disabled=true;
            energyButton.hidden=seatButton.hidden=pad.hidden=callPass.hidden=true;return true;
        }
        timeoutInput=false;
        const menuBlocked=menuOpen()||!contextOverlay.hidden;
        if(enabled&&!settingsOpen&&!menuBlocked){
            contextTarget=aimedBot();contextSeat=seatAction;contextDoor=contextLight=contextLeaflet=null;
            if(mode&&player&&!inspection&&!player.carrying&&!player.locked&&getLeaflets().length){contextRay.setFromCamera({x:0,y:0},lens);contextLeaflet=aimedLeaflet(getLeaflets(),contextRay.ray,player.feet);if(contextLeaflet)contextTarget=null;}
            if(mode&&player?.roomLightTarget&&!inspection){contextRay.setFromCamera({x:0,y:0},lens);contextLight=player.roomLightTarget(contextRay.ray);}
            if(contextLight){contextTarget=null;contextLeaflet=null;}
            if(mode&&!inspection&&player?.doorTarget&&!contextTarget&&!contextLight&&!contextLeaflet){
                contextRay.setFromCamera({x:0,y:0},lens);
                contextDoor=player.doorTarget(contextRay.ray);
            }
            const aimed=contextTarget?.id??null;
            if(aimed!==previousAim){
                attending=lookChanged||contextTarget?.statistic?aimed:null;
                attentionLeft=4;
            }
            previousAim=aimed;lookChanged=false;
            attentionLeft-=dt;
            attention(attentionLeft>0?attending:null,player?.feet);
            if(desk?.active&&!getBot()?.some(b=>b.statistic&&player&&b.feet.distanceTo(player.feet)<3.3))desk.close();
            if(root?.courtVisit&&player&&(nearDelay-=dt)<=0){
                nearDelay=.5;
                const near=getLeaflets().find(s=>s.item.kind==='event'&&s.point.distanceTo(player.feet)<2.4);
                if(near)root.dispatchEvent(new CustomEvent('court:near',{detail:{eventId:Number(near.item.id)}}));
            }
            if(!desk?.active)statisticDialog.observe(contextTarget);
            const list=contextActions();jump.disabled=!list.length;
            jump.textContent=list.length===1&&contextLight?'💡':'⋯';
            jump.setAttribute('aria-label',list.length===1?list[0].label+' (Alt)':'Контекстные действия (Alt)');
            reticle.classList.toggle('has-context',!!(contextTarget||contextLight||contextLeaflet||contextDoor));
        }else{contextDoor=contextLight=contextLeaflet=null;attention(null);statisticDialog.close();}
        energyButton.hidden=!enabled||settingsOpen||menuBlocked;
        if(player){
            const rest=player.energyResting,forced=player.energyForced&&player.energy<25;
            const label='⚡ '+Math.round(player.energy)+'%'+(forced?' · отдых до 25%':rest?' · продолжить':player.energy<99.99?' · отдых':'');
            if(energyButton.textContent!==label)energyButton.textContent=label;
            energyButton.disabled=!!forced||player.seated||player.carrying||player.jumping||(!rest&&(player.locked||player.energy>=99.99));
            energyButton.setAttribute('aria-label',forced?'Восстановление энергии до 25%':rest?'Прекратить отдых':'Отдохнуть и восстановить энергию');
            energyButton.dataset.resting=String(!!rest);
        }
        seatButton.hidden=!!mode||!enabled||settingsOpen||!seatAction;
        if(seatAction)seatButton.textContent=seatAction==='stand'?'Встать':'Сесть на скамейку';
        passEnabled=!!teammate&&enabled&&!settingsOpen;
        if(!passEnabled&&passInputs.size)clearPass();
        callPass.hidden=!!mode||!passEnabled||player?.carrying;
        if(!enabled||settingsOpen||menuBlocked)return false;
        if(player.seated||player.energyResting){if(charge)cancel();clearPass();clearMobile();pad.hidden=!player.seated;root.dataset.courtSeated=String(!!player.seated);return false;}
        root.dataset.courtSeated='false';
        const defense=!!opponent&&!player.carrying;
        steal.hidden=!!mode||!defense;
        block.hidden=!!mode||!defense;
        if(charge){
            if(!charge.drive&&(player.locked||charge.shove===!!player.carrying&&charge.shove!==undefined||!player.carrying&&!charge.shove))cancel();
            else if(charge.drive&&!player.carrying)cancel();else timing();
        }
        const icon=player.carrying?'◎':'✋';
        if(primary.textContent!==icon){
            primary.textContent=icon;
            primary.setAttribute('aria-label',player.carrying?'Бросок; назад + бросок — стэпбэк':'Тап — блок; удерживать — отбор');
        }
        primary.disabled=!player.carrying&&!opponent;
        if(player.carrying&&player.spareBall)primary.setAttribute('aria-label','Бросок запасным мячом — без очков матча');
        topAction.textContent=!player.carrying&&!player.underBasket&&passEnabled?'✋':'↑';
        topAction.setAttribute('aria-label',topAction.textContent==='✋'?'Запросить пас (удерживать)':'Прыжок / подбор');
        spinAction.disabled=crossAction.disabled=!player.carrying;
        passAction.textContent=player.carrying?'➤':'⇥';passAction.disabled=!!player.fallen;
        passAction.setAttribute('aria-label',player.carrying?'Пас; свайп — ложный пас':'Толчок — удерживай для выбора силы');
        pad.hidden=!mode&&!defense&&!charge&&callPass.hidden&&player.carrying;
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
        if(motion.lengthSq())onGameplay();
        if(!deferInput)player.steer(motion,mode===2&&!motion.lengthSq()?forward(yaw-MathUtils.clamp(wrapAngle(yaw-player.heading),-Math.PI/3,Math.PI/3)):dir,dt,held.has('walk'));
        const ring=mode===1&&player.carrying?player.basket(dir):null;
        const range=ring?Math.max(.5,ring.center.clone().sub(player.feet).dot(dir)):3.5;
        focus+=(range-focus)*(1-Math.exp(-dt*10));
        return !!charge||passInputs.size>0||held.size>0||Math.abs(focus-range)>.01;
    }
    function stepInput(dt){
        if(leafletReader.active||!enabled||settingsOpen||menuOpen()||!contextOverlay.hidden||!mode||!player||player.entering||timeoutInput||player.seated||player.energyResting)return;
        const held=new Set([...contacts.values(),...keys]);
        const axis=(a,b)=>Number(held.has(a))-Number(held.has(b));
        const dir=forward(yaw);
        const motion=dir.clone().multiplyScalar(axis('forward','back'))
            .addScaledVector(new Vector3(-dir.z,0,dir.x),axis('right','left')).normalize();
        player.steer(motion,mode===2&&!motion.lengthSq()?forward(yaw-MathUtils.clamp(wrapAngle(yaw-player.heading),-Math.PI/3,Math.PI/3)):dir,dt,held.has('walk'));
    }
    let entryWas=false;
    function frame(w,h){
        if(player?.entering&&bounds){
            entryWas=true;orbit.enabled=false;
            const dir=forward(player.heading);
            lens.aspect=w/h;lens.fov=76;lens.updateProjectionMatrix();
            lens.position.copy(player.feet).setY(player.height-.12).addScaledVector(dir,.09);
            lens.lookAt(lens.position.clone().add(dir).add(new Vector3(0,-.08,0)));
            lens.updateMatrixWorld();player.eyes(true);return lens;
        }
        if(entryWas){entryWas=false;player?.eyes(mode===2);if(player)yaw=player.heading;orbit.enabled=!mode;}
        if(!mode||!player||!bounds)return null;
        const viewYaw=mode===2?player.heading+MathUtils.clamp(wrapAngle(yaw-player.heading),-Math.PI/3,Math.PI/3):yaw;
        const dir=forward(viewYaw);
        lens.aspect=w/h;
        lens.fov=mode===2?76:65;
        lens.updateProjectionMatrix();
        const pos=lens.position.copy(player.feet),room=player.interiorBounds;
        const limits=axis=>room?(axis==='x'?[room.minX+.16,room.maxX-.16]:[room.minZ+.16,room.maxZ-.16]):axis==='x'?[-bounds.L/2-.45,bounds.L/2+.45]:[-bounds.W/2-.45,bounds.W/2+.45];
        if(inspection){
            const axis=forward(yaw+inspection.angle);
            const center=player.feet.clone().setY(player.height*.55+player.lift-(player.seatDrop??0)*.55);
            const elevation=inspection.elevation;
            let radius=4.35*Math.cos(elevation);
            for(const [key,extent] of [['x',bounds.L],['z',bounds.W]]){
                if(Math.abs(axis[key])<.001)continue;
                const [lo,hi]=limits(key);radius=Math.min(radius,Math.max(.15,axis[key]>0?center[key]-lo:hi-center[key])/Math.abs(axis[key]));
            }
            pos.copy(center).addScaledVector(axis,-radius);
            // Raise the camera progressively where a wall shortens the boom.
            const rise=4.35*Math.sin(elevation);
            pos.y+=MathUtils.lerp(Math.max(rise,2.1),rise,MathUtils.smoothstep(radius,.55,2.25));
            lens.lookAt(center);
            lens.updateMatrixWorld();
            return lens;
        }
        if(mode===1){
            // Shorten the boom at the wall instead of looking through the wall.
            let distance=4.35;
            for(const [axis,extent] of [['x',bounds.L],['z',bounds.W]]){
                if(Math.abs(dir[axis])<.001)continue;
                const [lo,hi]=limits(axis);distance=Math.min(distance,Math.max(.15,dir[axis]>0?pos[axis]-lo:hi-pos[axis])/Math.abs(dir[axis]));
            }
            pos.addScaledVector(dir,-Math.max(.22,distance));
            // Look over the shoulder so the torso does not mask a loose ball straight ahead.
            const shoulder=new Vector3(-dir.z,0,dir.x);
            const origin=pos.clone();
            pos.addScaledVector(shoulder,Math.min(.86,distance*.25));
            pos.x=MathUtils.clamp(pos.x,...limits('x'));
            pos.z=MathUtils.clamp(pos.z,...limits('z'));
            dir.multiplyScalar(distance+focus).add(origin).sub(pos).normalize();
            pos.y=room?Math.min(2.05,player.height+.25):player.height+.7+Math.max(0,1.9-distance)*.78;
            player.eyes(false);
            // Upward aim takes priority over full-body framing. Never clamp
            // the stored look direction based on the projected feet.
            if(distance<1.6)dir.copy(player.feet).sub(pos).setY(0).normalize();
        }else{
            pos.y=player.height-.12;
            pos.addScaledVector(dir,.09);
        }
        pos.y+=player.lift*(mode===1?.36:1)-(player.seatDrop??0);
        if(mode===2){const eye=player.eyePosition?.();if(eye)pos.copy(eye);}
        if(leafletReader.active){pos.y-=leafletReader.cameraDrop;lens.lookAt(leafletReader.lookTarget);}
        else lens.lookAt(pos.clone().add(dir).setY(pos.y+Math.tan(pitch)));
        lens.updateMatrixWorld();if(leafletReader.active)leafletReader.present(lens);
        return lens;
    }
    root.dataset.courtView="0";picker.hidden=pad.hidden=true;
    return {tick,stepInput,frame,score,guestLook(angle){yaw=angle;pitch=0;},suspend:clear,get mode(){return mode;},syncHash(){if(!leafletReader.active&&enabled&&isCourtGameActive()){const next=courtViewFromHash();if(next!==mode)change(next);}},rebuild(cfg){finishReading(true);bounds=cfg;},
        assign(next,remote=false){
            picker.options[0].disabled=remote;
            if(player!==next){change(0);player=next;if(next){const desired=isCourtGameActive()?courtViewFromHash():0;if(desired||remote)change(desired||1);}}
            enabled=!!next;picker.hidden=settings.hidden=!enabled;
            if(!enabled&&settingsOpen)closeSettings();
            if(!enabled){energyButton.hidden=true;seatButton.hidden=true;pad.hidden=true;passEnabled=false;callPass.hidden=true;clearPass();}
        },
        dispose(){finishReading(false);clear();leafletReader.dispose();desk?.dispose();statisticDialog.dispose();abort.abort();picker.remove();pad.remove();points.remove();inboundStatus.remove();timeoutStatus.remove();energyButton.remove();seatButton.remove();settings.remove();overlay.remove();contextOverlay.remove();delete root.dataset.courtView;}
    };
}
