import {botChanges} from './court-team-roster.js';
import {colorOptions,outfitFields} from './court-outfit.js';
import {isCourtGameActive,courtViewFromHash,courtGameHash,courtGameReturnPath} from './court-game-url.js';
import {replayClips} from './court-replay-clips.js';
import {subscribePublic,realtimeState} from '../../../js/realtime.js';

export function createCourtLive({stage,root,courtId,viewer,balls,request,setLive,bot,duel,photos=()=>[],lockerRoster=()=>[],benchRoster=()=>[],benchCanPass=()=>false,restingFrames=()=>[],setHosted=()=>{},receiveControl=()=>{},networkEnabled=false,setReplay=()=>{},resetForGame=()=>{},captureScene=()=>null,startRecorder=()=>false,stopRecorder=()=>{},recorderId=()=>null,teamPicker=()=>null,openReplay=()=>{},getPerformance=null,setPerformance=null,controlDiagnostics=null,contextConfig=()=>null,onMenuOpen=()=>{}}){
    const localExperiment=root.dataset.courtLocalExperiment==='1';
    networkEnabled=networkEnabled&&!localExperiment;
    let menu='',team='own',editBot=null,collapsed=true,nameBot=2,lineupSize=2,subIncoming=null;
    const base='/court-games/'+courtId;
    const tabKey='mskba:court-game:tab:'+courtId;
    let tab=crypto.randomUUID();try{tab=sessionStorage.getItem(tabKey)||tab;sessionStorage.setItem(tabKey,tab);}catch{}
    let game=null,joined=false,expanded=false,disposed=false,sending=false,reading=false,dirty=false,sequence=0,lastSent='',lastTime=0;
    let pending=[],lastCapture=0,lastCaptured='',lastFrameTime=0;
    let activitySequence=0,activitySent='',activityAt=0,activitySending=false,activityRetryAt=0,activityFailures=0,activityStarting=false,activityOptOut=false,activitySlotKey='',waitingJoin=false,joining=false,requestingJoin=false;
    function clearCapture(){pending=[];lastCapture=0;lastCaptured='';lastFrameTime=0;}
    const url=new URL(location.href);
    const invitation=url.searchParams.get('game_invite'),invitedGame=url.searchParams.get('game_id');
    let invitationPrompt=networkEnabled&&!!invitedGame,credentialShown=false,practice=false,epoch=0;
    const panel=document.createElement('section');panel.className='app-court-live-panel';
    const title=document.createElement('strong');title.textContent='Игра';title.hidden=true;
    const status=document.createElement('div');status.className='app-court-live-status';
    const roster=document.createElement('div');roster.className='app-court-live-roster';
    const actions=document.createElement('div');actions.className='app-court-live-actions';
    const error=document.createElement('div');error.setAttribute('role','status');error.className='app-court-live-error';
    const toggle=document.createElement('button');toggle.type='button';toggle.className='app-court-live-button court-menu-toggle';
    const body=document.createElement('div');body.className='court-menu-body';
    const utility=document.createElement('div');utility.className='court-menu-utility';
    const menuClose=document.createElement('button');menuClose.type='button';menuClose.className='app-court-live-button court-menu-close';menuClose.textContent='×';menuClose.setAttribute('aria-label','Закрыть меню');
    const menuHeader=document.createElement('header');menuHeader.className='court-menu-header';
    const menuTitle=document.createElement('strong');menuTitle.textContent='Меню';menuHeader.append(menuTitle,menuClose);
    body.append(menuHeader,title,status,roster,actions,error,utility);panel.append(body);
    panel.setAttribute('role','dialog');panel.setAttribute('aria-label','Игровое меню');panel.setAttribute('aria-modal','true');
    toggle.innerHTML='<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>';
    toggle.setAttribute('aria-haspopup','dialog');stage.append(toggle,panel);
    function closeMenu(){if(credentialShown||collapsed)return false;collapsed=true;menu='';render();request();return true;}
    function toggleMenu(){if(!expanded||credentialShown)return false;if(!collapsed)return closeMenu();onMenuOpen();collapsed=false;menu='';render();menuClose.focus({preventScroll:true});request();return true;}
    menuClose.addEventListener('click',closeMenu);
    panel.addEventListener('click',e=>{if(e.target===panel)closeMenu();});
    const photoOverlay=document.createElement('div');photoOverlay.className='court-photo-overlay';photoOverlay.hidden=true;
    photoOverlay.setAttribute('role','dialog');photoOverlay.setAttribute('aria-label','Снимок бота');
    const photoImage=document.createElement('img');photoImage.alt='Снимок с телефона бота';
    const photoClose=document.createElement('button');photoClose.type='button';photoClose.textContent='×';photoClose.setAttribute('aria-label','Закрыть снимок');photoClose.className='app-court-live-button';
    const photoCard=document.createElement('figure');photoCard.className='court-photo-card';
    const photoCaption=document.createElement('figcaption');
    photoCard.append(photoImage,photoCaption);photoOverlay.append(photoCard,photoClose);stage.append(photoOverlay);
    const configDialog=document.createElement('dialog');configDialog.className='app-court-player-config-dialog';
    configDialog.setAttribute('aria-label','Настройки игрока');stage.append(configDialog);
    configDialog.addEventListener('cancel',e=>{e.preventDefault();menu='team';render();});
    function closePhoto(){photoOverlay.hidden=true;photoImage.removeAttribute('src');}
    photoClose.addEventListener('click',closePhoto);
    photoOverlay.addEventListener('click',e=>{if(e.target===photoOverlay)closePhoto();});
    function escapePhoto(e){if(e.code==='Escape'&&!photoOverlay.hidden){e.stopPropagation();closePhoto();}}
    window.addEventListener('keydown',escapePhoto,true);
    function syncToggle(){
        for(const node of root.querySelectorAll('.court-view-select,.court-key-settings,.app-venue-court-immersive'))if(node.parentElement!==utility)utility.append(node);
        toggle.hidden=!expanded||credentialShown;
        body.hidden=collapsed&&expanded&&!credentialShown;
        root.dataset.courtMenuOpen=String(expanded&&!body.hidden);
        toggle.setAttribute('aria-expanded',String(!collapsed));
        toggle.setAttribute('aria-label',collapsed?'Развернуть меню':'Свернуть меню');
        panel.classList.toggle('is-collapsed',collapsed&&expanded&&!credentialShown);
    }
    toggle.addEventListener('click',toggleMenu);
    function button(text,handler){
        const node=document.createElement('button');node.type='button';node.textContent=text;node.className='app-court-live-button';
        node.addEventListener('click',async()=>{
            if(!expanded||!isCourtGameActive())return;
            error.textContent='';node.disabled=true;
            try{await handler();}catch(e){error.textContent=e.message;}finally{node.disabled=false;}
        });return node;
    }
    function field(tag,options={}){const node=document.createElement(tag);Object.assign(node,options);return node;}
    async function api(path='',data=null){
        if(localExperiment)throw new Error('В локальном эксперименте сетевые действия отключены.');
        const response=await fetch(base+path,{cache:'no-store',credentials:'same-origin',headers:{
            Accept:'application/json','X-Requested-With':'XMLHttpRequest','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content||'',
            ...(data?{'Content-Type':'application/json'}:{})},...(data?{method:'POST',body:JSON.stringify(data)}:{})});
        const body=await response.json().catch(()=>({}));
        if(!response.ok)throw new Error(Object.values(body.errors||{}).flat()[0]||body.message||'Не удалось выполнить действие.');
        return body;
    }
    let latestRecording=null,recording=null,replayReading=false,recordingBusy=false;
    const recordBadge=field('button',{type:'button',className:'court-recording-badge',hidden:true});
    stage.append(recordBadge);
    recordBadge.addEventListener('click',()=>finishRecording().catch(e=>{error.textContent=e.message;}));
    const replayBadge=field('span',{className:'court-replay-badge',hidden:true});
    stage.append(replayBadge);
    function durationLabel(ms){const n=Math.floor(ms/1000);return Math.floor(n/60)+':'+String(n%60).padStart(2,'0');}
    async function refreshReplay(force=false){
        if(localExperiment||replayReading||disposed)return;
        replayReading=true;
        try{
            const data=await api('?replay=1'+(!force&&latestRecording?'&known='+encodeURIComponent(latestRecording.id):''));
            if(disposed)return;
            const next=data.recording;
            if(next?.frames?.length){
                latestRecording=next;
                if(!expanded)setReplay(next);
            }else if(!next){latestRecording=null;if(!expanded)setReplay(null);}
            replayBadge.hidden=expanded||!latestRecording;
            if(latestRecording)replayBadge.textContent='Повтор последней активности · '+durationLabel(latestRecording.duration);
            render();request();
        }catch(e){if(expanded)error.textContent=e.message;}
        finally{replayReading=false;}
    }
    function recordApi(action,extra={}){return api('/command',{action,...extra});}
    async function beginRecording(id){
        if(localExperiment){if(!startRecorder(id))throw new Error('Игрок должен быть на скамейке.');render();request();return;}
        if(!viewer)throw new Error('Войдите, чтобы сохранить запись на площадке.');
        if(recording||recordingBusy)return;
        if(!startRecorder(id))throw new Error('Игрок должен сидеть или стоять на скамейке.');
        recordingBusy=true;
        try{
            const result=await recordApi('replay_start',{recorder:id});
            if(disposed||!expanded||recorderId()!==id){stopRecorder();return;}
            recording={id:result.id,bot:id,maxMs:result.maxMs??300000,start:null,last:-Infinity,index:0,count:0,queue:[],sending:null,stopping:false};
            recordBadge.hidden=false;recordBadge.textContent='● Запись · 0:00 · Стоп';render();request();
        }catch(e){stopRecorder();throw e;}
        finally{recordingBusy=false;}
    }
    async function flushRecording(r){
        if(r.sending)return r.sending;
        if(!r.queue.length)return;
        const batch=r.queue.slice(0,40),index=r.index;
        r.sending=(async()=>{
            await recordApi('replay_append',{recording:r.id,index,samples:batch});
            r.queue.splice(0,batch.length);r.index++;r.count+=batch.length;
        })();
        try{await r.sending;}finally{r.sending=null;}
    }
    async function finishRecording(){
        if(localExperiment){stopRecorder();render();request();return;}
        const r=recording;
        if(!r||r.stopping)return;
        r.stopping=true;stopRecorder();
        recordBadge.textContent='Сохранение записи…';render();
        try{
            if(r.sending)await r.sending;
            while(r.queue.length)await flushRecording(r);
            if(r.count<2){recording=null;recordBadge.hidden=true;render();throw new Error('Запись слишком короткая.');}
            await recordApi('replay_finish',{recording:r.id});
            recording=null;recordBadge.hidden=true;
            await refreshReplay(true);render();request();
        }catch(e){if(recording===r){r.stopping=false;r.failed=true;recordBadge.hidden=false;recordBadge.textContent='Повторить сохранение';}error.textContent=e.message;throw e;}
    }
    function recordTick(){
        if(localExperiment)return;
        const r=recording;
        if(!r||r.stopping||r.failed||!expanded)return;
        if(recorderId()!==r.bot){finishRecording().catch(()=>{});return;}
        const now=performance.now();
        if(now-r.last<125)return;
        const sample=captureScene();if(!sample?.camera||!sample.slots?.length)return;
        r.start??=now;const t=Math.round(now-r.start);
        if(t>r.maxMs||r.count+r.queue.length>=2400){finishRecording().catch(()=>{});return;}
        r.last=now;r.queue.push({...sample,t});
        recordBadge.textContent='● Запись · '+durationLabel(t)+' · Стоп';
        if(r.queue.length>=40&&!r.sending)flushRecording(r).catch(e=>{
            r.failed=true;stopRecorder();recordBadge.textContent='Повторить сохранение';error.textContent=e.message;
        });
    }
    const command=(action,extra={})=>api('/command',{action,tab,id:game?.id,...extra});
    function own(){return !practice&&joined&&expanded&&isCourtGameActive()?game?.players.find(p=>p.own):null;}
    const worldMode=()=>['activity','hosted'].includes(game?.mode);
    const hosting=()=>worldMode()&&game.owner&&!!own();
    const guest=()=>game?.mode==='hosted'&&!game.owner?own():null;
    let input={motion:[0,0],heading:[0,1],walk:false,gather:-1,call:false},inputActions=[],inputSequence=0,inputAt=0,inputSignature='',inputSending=false;
    const roundUnit=n=>Math.round(Math.max(-1,Math.min(1,Number(n)||0))*1000)/1000;
    const axis=v=>v?[roundUnit(v.x),roundUnit(v.z)]:null;
    function guestMove(motion,heading,walk=false){
        if(!guest())return;
        input.motion=axis(motion)??[0,0];input.heading=axis(heading)??input.heading;input.walk=!!walk;
    }
    function guestStop(){input.motion=[0,0];input.call=false;input.gather=-1;}
    function guestGather(value){input.gather=Math.max(-1,Math.min(1.25,Number(value)||0));}
    function guestCall(value){input.call=!!value;}
    function guestAction(type,dir,pitch,quality,strength){
        if(!guest()||inputActions.length>=16)return;
        if(type==='requestPass'){guestCall(quality);return;}
        if(!['shot','pass','behindPass','stepBack','jump','fakePass','block','steal','defend','feint','rest'].includes(type))return;
        inputActions.push({type,dir:axis(dir),pitch:Number.isFinite(pitch)?pitch:null,quality:Number.isFinite(quality)?quality:null,strength:Number.isFinite(strength)?strength:null});
    }
    async function sendControl(){
        if(!guest()||inputSending||disposed||document.hidden)return;
        const now=Date.now(),sig=JSON.stringify(input),moving=input.motion.some(n=>n!==0)||input.call||input.gather>=0;
        if(!inputActions.length&&sig===inputSignature&&now-inputAt<(moving?240:5000))return;
        const actions=inputActions.splice(0,8),id=game.id;
        inputSending=true;inputAt=now;
        try{
            await command('control',{control:{...input,actions,sequence:++inputSequence}});
            if(game?.id===id)inputSignature=sig;
        }catch(e){if(game?.id===id){error.textContent=e.message;refresh();}}
        finally{inputSending=false;}
    }
    function showActivity(activity){
        if(!game||!worldMode()||hosting()||practice||!activity)return;
        if(game.activity?.sequence>activity.sequence)return;
        game.activity=activity;
        const slots=activity.slots.map(s=>({ballId:s.frame.ballId,membership:game.id+':'+s.frame.ballId,actor:s.actor,parked:s.parked,striped:s.striped,number:s.number,state:{...s.frame,rest:s.rest??null}}));
        const remoteControl=guest()?.ballId??null;
        const key=JSON.stringify([remoteControl,game.mode,slots.map(s=>[s.ballId,s.actor,s.parked,s.striped,s.number])]);
        if(key!==activitySlotKey||remoteControl||activity.match){
            activitySlotKey=key;
            setLive({id:game.id,activity:true,hosted:game.mode==='hosted',remoteControl,match:activity.match,capacity:17,ownBall:null,players:slots});
        }
        for(const s of slots)balls[s.ballId-1]?.applyRemote(s.state);
        request();
    }
    function syncScene(){
        if(worldMode()){
            if(hosting()||practice){
                activitySlotKey='';
                setHosted(game.mode==='hosted'&&!practice?game.players.filter(p=>!p.own):[]);
                setLive(null);
                if(hosting())for(const packet of game.controls??[])receiveControl(packet);
            }
            else if(game.activity){setHosted([]);showActivity(game.activity);}
            else {activitySlotKey='';setLive({id:game.id,activity:true,capacity:17,ownBall:null,players:[]});}
        }else{
            setHosted([]);activitySlotKey='';
            setLive(game&&!practice?{id:game.id,capacity:game.capacity,ownBall:own()?.ballId??null,players:game.players}:null);
        }
    }
    async function startActivity(){
        if(!networkEnabled||!expanded||!viewer||game||activityStarting||activityOptOut||disposed||practice)return;
        activityStarting=true;epoch++;
        try{
            const data=await command('start',{mode:'activity',capacity:3});
            if(disposed||!expanded){
                if(data.game)await command('leave',{id:data.game.id}).catch(()=>{});
                return;
            }
            epoch++;game=data.game;joined=true;activitySequence=0;activitySent='';activityAt=0;activityRetryAt=0;activityFailures=0;
            accept(data.game);publishActivity(true);
        }catch(e){if(!game)refresh();}
        finally{activityStarting=false;}
    }
    async function publishActivity(force=false){
        if(!hosting()||activitySending||disposed||document.hidden)return;
        const now=Date.now();
        if(now<activityRetryAt||!force&&now-activityAt<(game.mode==='hosted'?150:330))return;
        const round=n=>Math.round(n*1000)/1000;
        const resting=new Map(restingFrames().map(s=>[s.id,s]));
        const slots=balls.filter(b=>b.player.sceneVisible||resting.has(b.player.id)).map(b=>{
            const p=b.player,frame=b.snapshot(),rest=resting.get(p.id);
            if(rest){frame.athlete=rest.athlete;frame.motion=rest.motion;frame.lift=0;frame.defense=[0,0];}
            return {actor:!!rest||p.hasActor,parked:p.parked||!p.sceneVisible,striped:p.striped,number:rest?.number||p.number||'01',rest:rest?.pose??p.seatPose??null,
                frame:{...frame,position:frame.position.map(round),velocity:frame.velocity.map(round),spin:round(frame.spin),dribbleClock:round(frame.dribbleClock)}};
        });
        if(!slots.length)return;
        const match=duel.mode==='team'&&duel.teamRim?{rim:duel.teamRim.toArray().map(round),score:[duel.teamScore.own,duel.teamScore.rival],size:duel.teamSize,opening:duel.opening?.id??0,checking:duel.checking,started:duel.started,inbound:duel.inbound}:null;
        const signature=JSON.stringify([duel.mode,match,slots]);
        if(!force&&signature===activitySent&&now-activityAt<10000)return;
        activitySending=true;activityAt=now;
        const sequence=++activitySequence,id=game.id;
        const stamp=Math.max(lastFrameTime+1,now);lastFrameTime=stamp;
        try{
            const activity={mode:duel.mode||'practice',match,sequence,slots:slots.map(s=>({...s,frame:{...s.frame,sequence,time:stamp}}))};
            await command('activity',{activity});activityFailures=0;activityRetryAt=0;
            if(game?.id===id&&hosting()){activitySent=signature;game.activity=activity;render();}
        }catch(e){
            activityRetryAt=Date.now()+Math.min(15000,1000*2**Math.min(4,activityFailures++));
            if(game?.id===id){error.textContent='Трансляция: '+e.message;refresh();}
        }
        finally{activitySending=false;}
    }
    async function askJoin(){
        if(waitingJoin)return;
        waitingJoin=requestingJoin=true;epoch++;
        try{const data=await command('request_join');epoch++;requestingJoin=false;accept(data.game);}
        catch(e){waitingJoin=false;throw e;}finally{requestingJoin=false;}
    }
    async function decideJoin(id,accepted){
        epoch++;const data=await command('decide_join',{requestId:id,accept:accepted});epoch++;accept(data.game);
        if(accepted)send(true);
    }

    function accept(next){
        if(disposed)return;
        if(next&&game&&next.id===game.id&&next.revision<game.revision)return;
        if(['activity','hosted'].includes(next?.mode)&&next.id===game?.id&&game.activity?.sequence>(next.activity?.sequence??0))next.activity=game.activity;
        if(game?.id!==next?.id){joined=false;sequence=0;lastSent='';activitySlotKey='';guestStop();inputActions=[];inputSequence=0;inputSignature='';clearCapture();balls.forEach(ball=>ball.resetLocal(true));}
        if(next&&game?.id===next.id)for(const player of next.players){
            const previous=game.players.find(p=>p.ballId===player.ballId&&p.membership===player.membership);
            if(!previous&&next.mode!=='hosted')balls[player.ballId-1]?.resetLocal(true);
            if(previous?.state&&(!player.state||previous.state.sequence>player.state.sequence))player.state=previous.state;
        }
        const oldMode=game?.mode;
        game=next;
        if(['activity','hosted'].includes(oldMode)&&!['activity','hosted'].includes(next?.mode)){
            if(oldMode==='hosted'){setHosted([]);duel.configure(null);guestStop();inputActions=[];}
            sequence=0;clearCapture();lastSent='';
            // Activity and per-player streams have independent sequence spaces.
            balls.forEach(ball=>ball.resetLocal(true));
        }
        if(joined&&!game?.players.some(p=>p.own))joined=false;
        const member=own();
        syncScene();
        for(const player of practice||worldMode()?[]:game?.players??[]){
            if(player.ballId===member?.ballId)continue;
            if(player.frames?.length)balls[player.ballId-1]?.applyRemoteBatch(player.frames);
            if(player.state)balls[player.ballId-1]?.applyRemote(player.state);
        }
        render();request();
        if(expanded&&waitingJoin&&game?.players.some(p=>p.own)&&!joined&&!joining){
            waitingJoin=false;joining=true;join().catch(e=>error.textContent=e.message).finally(()=>joining=false);
        }else if(waitingJoin&&!requestingJoin&&game&&!game.requested&&!game.players.some(p=>p.own)){waitingJoin=false;error.textContent='Запрос больше не ожидает решения.';render();}
        if(!game&&expanded&&!activityOptOut)queueMicrotask(startActivity);
    }
    async function refresh(){
        if(!networkEnabled)return refreshReplay();
        if(disposed)return;
        if(reading){dirty=true;return;}
        reading=true;dirty=false;const generation=epoch;
        try{const data=await api();if(generation===epoch)accept(data.game);}
        catch(e){if(!game)error.textContent=e.message;}
        finally{reading=false;if(dirty&&!disposed)queueMicrotask(refresh);}
    }
    function invitationData(){return {id:game?.id,token:invitedGame===game?.id?invitation:null};}
    async function join(){
        const wasActivity=worldMode();
        epoch++;const data=await command('join',invitationData());epoch++;joined=true;practice=false;game=data.game;
        const member=game.players.find(p=>p.own);
        sequence=member?.state?.sequence??0;clearCapture();lastFrameTime=member?.state?.time??0;
        if(wasActivity){activitySequence=game.activity?.sequence??0;activitySent='';activityAt=0;activitySlotKey='';inputSequence=member?.controlSequence??0;guestStop();inputActions=[];inputSignature='';}
        if(member?.state){balls[member.ballId-1]?.applyRemote(member.state,true);balls[member.ballId-1]?.resetLocal(false);}
        else balls[member.ballId-1]?.resetLocal(true);
        invitationPrompt=false;accept(data.game);send(true);
        if(invitedGame===game.id){url.searchParams.delete('game_invite');url.searchParams.delete('game_id');history.replaceState(history.state,'',courtGameReturnPath(url));}
    }
    async function start(mode,capacity){
        epoch++;const data=await command('start',{mode,capacity});epoch++;joined=true;practice=false;game=data.game;sequence=0;lastSent='';clearCapture();
        balls[0].resetLocal(true);accept(data.game);send(true);
    }
    let lastNumberState='';
    function capture(force=false){
        const numberState=duel.numberFor(1)+':'+!!balls[0]?.player.numberLocked;
        if(lastNumberState!==numberState){lastNumberState=numberState;render();}
        updateScores();recordTick();
        if(!networkEnabled)return;
        const member=own();if(!member||disposed||worldMode())return;
        const now=performance.now();
        if(!force&&now-lastCapture<32)return;
        lastCapture=now;
        const ball=balls[member.ballId-1]?.snapshot();if(!ball)return;
        // Millimetre precision is enough for the 3D model and keeps batches small.
        const round=n=>Math.round(n*1000)/1000;
        const sample={...ball,position:ball.position.map(round),velocity:ball.velocity.map(round),spin:round(ball.spin),dribbleClock:round(ball.dribbleClock)};
        const serialized=JSON.stringify(sample);
        if(!force&&serialized===lastCaptured&&Date.now()-lastTime<10000)return;
        lastCaptured=serialized;
        lastFrameTime=Math.max(lastFrameTime+1,Math.floor(performance.timeOrigin+now));
        pending.push({...sample,time:lastFrameTime,sequence:++sequence});
        // Keep at most six seconds if the network is stalled.
        if(pending.length>180)pending.splice(0,pending.length-180);
    }
    async function send(force=false){
        const member=own();if(hosting()){publishActivity(force);return;}if(guest()){sendControl();return;}if(!member||sending||disposed)return;
        capture(force);
        if(!pending.length)return;
        const frames=pending.splice(0,24);
        sending=true;const id=game.id;
        try{
            await command('update',{ball:frames.at(-1),frames});
            lastTime=Date.now();lastSent=JSON.stringify(frames.at(-1));
        }catch(e){error.textContent=e.message;if(game?.id===id){joined=false;clearCapture();setLive({capacity:game.capacity,ownBall:null,players:game.players});render();}}
        finally{sending=false;if(pending.length>=12&&own()&&game?.id===id)queueMicrotask(()=>send());}
    }
    function auth(){
        // Reuse the site's full login dialog with a same-page return.
        if(game&&invitedGame===game.id)try{sessionStorage.setItem('mskba:court-game:join:'+courtId,game.id);}catch{}
        const trigger=field('button',{type:'button',hidden:true});
        trigger.dataset.authTrigger='';trigger.dataset.authRedirect=courtGameReturnPath();
        document.body.append(trigger);trigger.click();trigger.remove();
    }
    function signup(){
        const form=field('form');form.className='app-court-live-signup';
        const nick=field('input',{type:'text',placeholder:'Никнейм',required:true,minLength:3,maxLength:30,autocomplete:'username',pattern:'[a-z][a-z0-9_]{1,28}[a-z0-9]'});
        const consent=field('input',{type:'checkbox',required:true});
        const label=field('label');const link=field('a',{href:'/personal-data-consent',target:'_blank',textContent:'Согласие на обработку данных'});
        label.append(consent,link,document.createTextNode(' · Никнейм будет виден игрокам и зрителям.'));
        const submit=field('button',{type:'submit',textContent:'Создать аккаунт и играть',className:'app-court-live-button'});
        form.append(nick,label,submit);
        form.addEventListener('submit',async e=>{
            e.preventDefault();submit.disabled=true;
            try{
                const data=await api('/register',{nickname:nick.value,privacy_consent:consent.checked,game_id:game.id,token:invitationData().token});
                document.querySelector('meta[name=csrf-token]')?.setAttribute('content',data.csrf_token);
                // No contact exists yet. Show the temporary credential once;
                // do not store it in localStorage, URLs or the live channel.
                credentialShown=true;collapsed=false;syncToggle();form.replaceChildren(field('p',{textContent:'Аккаунт создан. Сохраните временный пароль, затем добавьте подтверждённый контакт в кабинете.'}),
                    field('input',{type:'text',readOnly:true,value:data.username}),field('input',{type:'text',readOnly:true,value:data.password}),
                    button('Сохранено — войти в игру',()=>{try{sessionStorage.setItem('mskba:court-game:join:'+courtId,game.id);}catch{}location.reload();}));
                actions.replaceChildren(form);
            }catch(e){error.textContent=e.message;submit.disabled=false;}
        });
        actions.append(form);
    }
    function displayedScore(p){return practice?String(p.state?.score??0):String(balls[p.ballId-1]?.score()??p.state?.score??0);}
    function updateScores(){
        for(const node of actions.querySelectorAll('[data-court-energy]')){
            const p=balls[Number(node.dataset.courtEnergy)-1]?.player;
            if(!p)continue;
            const value=' · ⚡ '+Math.round(p.energy)+'%'+(p.energyResting?' · отдых':p.arriving?' · вход':p.warmupKind==='chat'?' · общение':p.warmupKind==='walk'?' · прогулка':p.warmupKind==='idle'?' · отдыхает':p.warming?' · разминка':'');
            if(node.textContent!==value)node.textContent=value;
        }
        for(const node of actions.querySelectorAll('[data-court-start]')){
            const ids=node.dataset.courtSelected?.split(',').filter(Boolean).map(Number);
            const entering=duel.roster.filter(c=>(!ids||ids.includes(c.id))&&balls[c.id-1]?.player.arriving).length;
            const waiting=node.dataset.courtWait==='true'&&entering>0;
            node.disabled=waiting||node.dataset.courtStart==='false';
            if(node.dataset.courtWait==='true')node.title=waiting?'Ещё входят на площадку: '+entering:node.dataset.courtStart==='false'?'Проверьте стартовый состав':'';
            if(node.dataset.courtWait==='true'&&node.dataset.courtStart==='true')node.textContent=waiting?'Ожидаем вход: '+entering:'Начать игру';
        }
        roster.querySelectorAll('b').forEach((node,i)=>{
        const p=game?.players[i];if(p){const value=displayedScore(p);if(node.textContent!==value)node.textContent=value;}
    });}
    async function invite(){
        const result=await command('invite');accept(result.game);
        const input=field('input',{readOnly:true,value:result.url});input.setAttribute('aria-label','Ссылка приглашения');
        actions.append(input);input.select();
        try{await navigator.clipboard.writeText(result.url);error.textContent='Ссылка скопирована';}
        catch{error.textContent='Скопируйте ссылку';}
    }
    let rendered='';
    function render(){
        syncToggle();
        if(credentialShown){panel.hidden=!expanded;return;}
        const member=own(),isMember=game?.players.some(p=>p.own),localHost=hosting();
        const canHostTeam=game?.activity?.mode==='team'&&!!game.activity.match&&game.activity.slots.some(s=>s.actor&&!s.rest&&s.frame.ballId>1&&s.frame.ballId!==7);
        const chosenRoster=teamPicker();
        const key=JSON.stringify([lockerRoster(),contextConfig(nameBot),contextConfig(editBot),chosenRoster?.team?.id,chosenRoster?.teams?.length,chosenRoster?.loading,chosenRoster?.reserve?.map(p=>p.memberId),expanded,practice,menu,duel.mode,duel.teamSize,duel.roster,duel.training,duel.started,duel.paused,duel.opening,duel.timeout?.side,duel.teamNames,duel.numberFor(1),balls[0]?.player.numberLocked,duel.nameFor(2),nameBot,benchRoster().map(a=>[a.id,a.name,a.returning,a.seated,a.standing,a.holding,a.recording]),recording?.bot,recording?.stopping,latestRecording?.id,menu==='bench'?benchCanPass():null,team,editBot,menu==='photos'?photos()[0]?.id:null,game?.id,game?.mode,game?.owner,game?.capacity,game?.players.map(p=>[p.ballId,p.name,p.avatar,p.online,p.own]),joined,invitationPrompt,game?.requested,game?.requests?.map(r=>[r.id,r.name]),game?.activity?.mode,game?.activity?.slots?.filter(s=>s.actor).length,game?.activity?.match?.score]);
        if(menu!=='team-config'||!expanded){if(configDialog.open)configDialog.close();}
        if(rendered===key){if(!collapsed)updateScores();return;}rendered=key;
        panel.hidden=!expanded&&!game;
        status.textContent=localHost?(game.mode==='hosted'?'Совместный стритбол · ты ведущий':'Активность в прямом эфире'):guest()?'Совместный стритбол · ты в игре':worldMode()?'На площадке идёт '+(game.activity?.mode==='team'?'стритбол':'игра')+' · '+(game.activity?.slots?.filter(s=>s.actor).length??1)+' игрок(ов)'+(game.activity?.match?' · '+game.activity.match.score.join(' : '):''):practice?'Локальная тренировка':game?(game.players.length+'/'+game.capacity+' · '+(member?'Вы в игре':'Просмотр')):(expanded?'Локальная тренировка':'');
        status.hidden=expanded&&(!game||practice)&&!invitationPrompt;
        roster.replaceChildren();actions.replaceChildren();
        for(const p of game?.players??[]){
            const row=field('div',{className:'app-court-live-player'});
            if(p.avatar)row.append(field('img',{src:p.avatar,alt:''}));
            else row.append(field('span',{textContent:'♙'}));
            row.append(field('span',{textContent:p.name+(p.own?' (вы)':'')+(p.online?'':' · офлайн')}),field('b',{textContent:displayedScore(p)}));
            roster.append(row);
        }
        if(!expanded)return;
        menuTitle.textContent=menu==='bot-actions'?'Взаимодействие с игроком':menu==='context-format'?'Участвовать в игре':'Меню';
        if(!game&&chosenRoster?.teams?.length&&['','game','streetball','basketball','team'].includes(menu)){
            const label=field('label',{className:'app-court-team-select',textContent:'За какую команду играем? '});
            const select=field('select',{disabled:chosenRoster.locked||chosenRoster.loading});
            select.append(field('option',{value:'',textContent:'Без команды'}));
            for(const t of chosenRoster.teams)select.append(field('option',{value:String(t.id),textContent:t.name+(t.number?' #'+t.number:'')}));
            select.value=String(chosenRoster.team?.id??'');
            select.addEventListener('change',async()=>{select.disabled=true;try{await bot('my-team',select.value);}catch(e){error.textContent=e.message;}finally{render();}});
            label.append(select);actions.append(label);
        }
        if(!game&&chosenRoster?.team&&chosenRoster.reserve.length&&(menu==='team'||menu==='bench')){
            actions.append(field('strong',{textContent:'Резерв ('+chosenRoster.reserve.length+')'}));
            for(const p of chosenRoster.reserve){
                const row=field('div',{className:'app-court-live-player'});row.append(field('span',{textContent:p.name+' #'+p.number}));
                const candidates=duel.roster.filter(c=>c.team==='own');
                if(candidates.length&&!duel.opening&&!duel.inbound){
                    const select=field('select');select.append(field('option',{value:'',textContent:'Выпустить вместо...'}));
                    for(const c of candidates)select.append(field('option',{value:String(c.id),textContent:c.name+' #'+c.number}));
                    select.addEventListener('change',()=>{if(select.value&&!bot('reserve-swap',{incoming:p.memberId,outgoing:Number(select.value)}))error.textContent='Игрок пока не готов к замене';render();});
                    row.append(select);
                }actions.append(row);
            }
        }
        if(game?.owner&&member&&game.requests?.length){
            for(const r of game.requests){
                actions.append(field('strong',{textContent:r.name+' хочет присоединиться'}));
                actions.append(button(game.mode==='activity'&&!canHostTeam?'Принять · сетевая тренировка':'Принять',()=>decideJoin(r.id,true)),
                    button('Отклонить',()=>decideJoin(r.id,false)));
            }
            if(game.mode==='activity')actions.append(field('small',{textContent:canHostTeam?'Игрок займёт свободное место бота, матч продолжится.':'При принятии запроса локальная игра сменится сетевой тренировкой с отдельными мячами.'}));
        }
        if(localHost&&game.mode==='hosted'){
            if(!duel.started&&!duel.opening)actions.append(button('Начать игру',()=>{if(!bot('team-start'))throw new Error('Состав ещё не готов.');render();}));
            actions.append(field('small',{textContent:'Игроки подключены к текущему матчу. Состав и счёт сохраняются.'}));
            if(game.players.length<game.capacity)actions.append(field('small',{textContent:'Можно принимать новые запросы на свободные места ботов.'}));
            actions.append(button('Завершить совместную игру',async()=>{activityOptOut=true;epoch++;const result=await command('leave');epoch++;joined=false;accept(result.game);}));
            return;
        }
        if(!game||practice||localHost){
            if(invitationPrompt&&!game){status.hidden=false;status.textContent='Приглашение больше не действует';invitationPrompt=false;}
            const show=next=>{menu=next;if(next==='performance')rendered='';render();};
            const back=button('Назад',()=>show(''));
            const dismiss=async(id=null)=>{
                if(recording&&(id===null||recording.bot===id)){
                    if(recording.stopping)throw new Error('Запись ещё сохраняется.');
                    await finishRecording();
                }
                if(!bot(id===null?'dismiss-all':'dismiss',id))throw new Error('Не удалось отправить игрока из зала.');
                show(duel.mode==='team'?'team':'');
            };
            const dismissButton=(id=null)=>{
                const node=button(id===null?'Выгнать всех':'Выгнать',()=>dismiss(id));
                node.classList.add('court-dismiss');return node;
            };
            const addIndividual=()=>{
                if(!bot('roster-open'))return;
                if(duel.roster.length+benchRoster().filter(a=>!duel.roster.some(c=>c.id===a.id)).length>=15)return;
                const ownCount=duel.roster.filter(c=>c.team==='own').length+1,rivalCount=duel.roster.filter(c=>c.team==='rival').length;
                team=ownCount<=rivalCount?'own':'rival';editBot=null;show('team-config');
            };
            const canLineup=size=>(size!==5||duel.fullCourtAvailable)&&duel.roster.filter(c=>c.team==='own').length>=size-1&&duel.roster.filter(c=>c.team==='rival').length>=size;
            const chooseLineup=size=>{if(bot('team-size',size)){lineupSize=size;show('lineup');}};
            const startOptions=(size)=>{
                const own=duel.roster.filter(c=>c.team==='own').length,rival=duel.roster.filter(c=>c.team==='rival').length;
                const valid=canLineup(size);
                const start=button((size===5?'Начать баскетбол ':'Начать стритбол ')+size+'×'+size,()=>chooseLineup(size));
                start.dataset.courtStart=String(valid);start.disabled=!valid;
                if(size===5)start.classList.add('court-start-primary');
                const hint=field('small',{className:'court-start-hint',textContent:'Состав: '+Math.min(size,own+1)+'/'+size+' и '+Math.min(size,rival)+'/'+size+(valid?' · выбрать стартовых':size===5&&!duel.fullCourtAvailable?' · нужны два кольца':' · добавьте недостающих игроков')});
                return [start,hint];
            };
            const energyLabel=(node,id)=>{
                const span=field('span');span.dataset.courtEnergy=String(id);node.append(span);return node;
            };
            if(menu==='bot-actions'){
                const id=nameBot,member=duel.roster.find(p=>p.id===id),resting=benchRoster().find(a=>a.id===id);
                const p=balls[id-1]?.player;
                const guest=contextConfig(id);
                actions.append(field('strong',{textContent:(resting?.name||member?.name||guest?.name||duel.nameFor(id))+' · № '+(member?.number??p?.number??duel.numberFor(id))}));
                if(guest&&!duel.started&&!duel.opening){
                    actions.append(button('Настройки игрока',()=>{team=guest.team??'rival';editBot=id;show('team-config');}));
                    const seatAction=button(resting?(resting.returning?'Возвращается…':'На разминку'):'На скамейку',()=>{const onBench=benchRoster().some(a=>a.id===id);if(!bot(onBench?'context-warmup':'context-bench',id))throw new Error('Действие сейчас недоступно.');closeMenu();});
                    seatAction.disabled=!!resting&&(resting.returning||resting.recording);
                    actions.append(seatAction);
                    actions.append(button(duel.training?'Присоединиться к тренировке':'Совместная тренировка',()=>{if(!bot('context-join',{id,training:true}))throw new Error('Игрок пока не готов.');closeMenu();}));
                    if(!duel.training)actions.append(button('Участвовать в игре',()=>show('context-format')));
                    if(resting?.roomKey&&resting.resting&&!resting.returning){
                        const pass=button('Пас игроку',()=>bot('bench-pass',id));pass.disabled=resting.holding||resting.recording||!benchCanPass();actions.append(pass);
                        const film=button(resting.recording?'Закончить съёмку (имитация)':'Снимать (имитация)',()=>resting.recording?finishRecording():beginRecording(id));film.disabled=resting.holding||recorderId()!=null&&recorderId()!==id;actions.append(film);
                    }
                    actions.append(dismissButton(id),button('Закрыть',closeMenu));
                    return;
                }
                if(resting){
                    const returning=button(resting.returning?'Возвращается…':!duel.started&&!duel.opening?'На разминку':'Вернуть',()=>{if(!bot('bench-return',id))throw new Error('Не удалось вернуть игрока.');render();});
                    returning.disabled=resting.returning||resting.recording||recording?.bot===id||!!duel.mode&&duel.mode!==resting.config?.mode;
                    actions.append(returning);
                    const record=button(recording?.bot===id?'Остановить запись':'Снимать на видео',()=>recording?.bot===id?finishRecording():beginRecording(id));
                    record.disabled=!resting.resting||resting.returning||resting.holding||!!recording&&recording.bot!==id||recordingBusy||!!recording?.stopping;
                    if(!resting.resting)record.title='Игрок ещё идёт к скамейке';
                    if(localExperiment){record.textContent=resting.recording?'Закончить съёмку (имитация)':'Снимать (имитация)';record.disabled=(!resting.resting&&!resting.recording)||resting.returning||resting.holding||recorderId()!=null&&recorderId()!==id;const imitation=button(record.textContent,()=>resting.recording?finishRecording():beginRecording(id));imitation.disabled=record.disabled;actions.append(imitation);}else actions.append(record);
                    if(resting.resting&&!resting.returning){
                        const pass=button('Пас игроку',()=>bot('bench-pass',id));
                        pass.disabled=resting.holding||resting.recording||!benchCanPass();actions.append(pass);
                    }
                }else if(member||id===2&&duel.mode){
                    const seat=button('На скамейку',()=>{if(!bot('bench-single',id))throw new Error('Не удалось отправить игрока на скамейку.');render();});
                    seat.disabled=!!duel.isRemote(id);
                    actions.append(seat);
                    const video=button('Снимать на видео',()=>{});video.disabled=true;video.title='Сначала отправьте игрока на скамейку';actions.append(video);
                    if(member)actions.append(button('Настройки игрока',()=>{team=member.team;editBot=id;show('team-config');}));
                    else actions.append(button('Настройки игрока',()=>show('bot')));
                }
                if(member&&!duel.started&&!duel.opening&&!duel.training){
                    actions.append(button('Совместная тренировка',()=>{if(bot('team-training'))closeMenu();}));
                    actions.append(button('Участвовать в игре',()=>show('context-format')));
                }
                if((resting||member||id===2&&duel.mode)&&!duel.isRemote(id))actions.append(dismissButton(id));
                actions.append(button('Имя игрока',()=>show('bot-name')),button('Назад',()=>show(resting?'bench':duel.mode==='team'?'team':'bot')));
            }else if(menu==='context-format'){
                const id=nameBot;
                actions.append(field('strong',{textContent:'Формат игры'}));
                for(const size of [1,2,3]){
                    const node=button(size+'×'+size,()=>{
                        if(!bot('context-join',{id,size}))throw new Error('Не удалось пригласить игрока.');
                        show('team');
                    });
                    actions.append(node);
                }
                actions.append(button('Назад',()=>show('bot-actions')));
            }else if(menu==='bot-name'){
                const form=field('form',{className:'app-court-team-form'});
                const label=field('label',{textContent:'Имя бота'});
                const input=field('input',{type:'text',maxLength:32,value:duel.nameFor(nameBot),placeholder:'Случайное имя'});
                label.append(input);form.append(label,field('button',{type:'submit',className:'app-court-live-button',textContent:'Сохранить'}));
                form.addEventListener('submit',e=>{e.preventDefault();if(bot('bot-name',{id:nameBot,name:input.value}))show('bot-actions');});
                actions.append(form);
                const resting=benchRoster().find(a=>a.id===nameBot);
                if(resting?.resting&&!resting.returning&&!resting.holding){
                    const record=button(recording?.bot===resting.id?'Остановить запись':'Запись',()=>recording?.bot===resting.id?finishRecording():beginRecording(resting.id));
                    record.disabled=!!recording&&recording.bot!==resting.id||recordingBusy||!!recording?.stopping;
                    if(localExperiment){const imitation=button(resting.recording?'Закончить съёмку (имитация)':'Снимать (имитация)',()=>resting.recording?finishRecording():beginRecording(resting.id));imitation.disabled=recorderId()!=null&&recorderId()!==resting.id;actions.append(imitation);}else actions.append(record);
                }
                actions.append(button('Назад',()=>show('bot-actions')));
            }else if(menu==='my-number'){
                if(balls[0]?.player.numberLocked){
                    actions.append(field('strong',{textContent:'Номер на форме · '+duel.numberFor(1)}),field('small',{textContent:'Номер уже нанесён на выбранную форму. Изменить его можно только при выборе формы без номера.'}),back);return;
                }
                const form=field('form',{className:'app-court-team-form'});
                const label=field('label',{textContent:'Номер на форме'});
                const input=field('input',{type:'text',inputMode:'numeric',maxLength:2,pattern:'[0-9]{1,2}',value:duel.numberFor(1),placeholder:'Случайный'});
                label.append(input);form.append(label,field('button',{type:'submit',className:'app-court-live-button',textContent:'Сохранить'}));
                const warning=field('small');form.append(warning);
                form.addEventListener('submit',e=>{e.preventDefault();if(!form.reportValidity())return;if(bot('number',input.value))show(duel.mode==='team'?'team':'');else warning.textContent='Выберите свободный номер от 01 до 99.';});
                actions.append(form,back);
            }else if(menu==='lockers'){
                for(const room of lockerRoster()){
                    actions.append(field('strong',{textContent:room.name+' · '+room.people.length}));
                    for(const g of room.people){
                        const call=button(g.name+(g.returning?' · выходит':' · позвать в зал'),()=>{if(!bot('locker-summon',g.id))throw new Error('Игрок пока не готов.');render();});call.disabled=g.returning;actions.append(call);
                    }
                }
                actions.append(back);
            }else if(menu==='bench'){
                actions.append(field('strong',{textContent:'На скамейке'}));
                for(const a of benchRoster()){
                    const label=(a.name||duel.nameFor(a.id))+' · ⚡ '+Math.round(a.energy??100)+'%'+(a.returning?' · возвращается':a.seated?' · сидит':a.standing?' · отдыхает':' · идёт отдыхать');
                    actions.append(button(label,()=>{nameBot=a.id;show('bot-actions');}));
                    const backToCourt=button('Вернуть на площадку',()=>{if(!bot('bench-return',a.id))throw new Error('Не удалось вернуть игрока.');render();});
                    backToCourt.disabled=a.returning||!!duel.mode&&duel.mode!==a.config?.mode;
                    if(a.recording||recording?.bot===a.id)backToCourt.disabled=true;
                    actions.append(backToCourt);
                    if(a.resting&&!a.returning&&!a.holding){
                        const record=button(recording?.bot===a.id?(recording.stopping?'Сохранение…':'Остановить запись'):'Снимать на видео',()=>recording?.bot===a.id?finishRecording():beginRecording(a.id));
                        record.disabled=!!recording&&recording.bot!==a.id||recordingBusy||!!recording?.stopping;
                        if(localExperiment){const imitation=button(a.recording?'Закончить съёмку (имитация)':'Снимать (имитация)',()=>a.recording?finishRecording():beginRecording(a.id));imitation.disabled=recorderId()!=null&&recorderId()!==a.id;actions.append(imitation);}else actions.append(record);
                    }
                    if(a.resting&&!a.returning){
                        const pass=button(a.holding?'Мяч у бота':'Пас · '+(a.name||duel.nameFor(a.id)),()=>bot('bench-pass',a.id));
                        pass.disabled=a.recording||a.holding||!benchCanPass();actions.append(pass);
                    }
                }
                if(benchRoster().length)actions.append(dismissButton());
                actions.append(back);
            }else if(menu==='substitute'){
                const saved=benchRoster().find(a=>a.id===subIncoming);
                actions.append(field('strong',{textContent:'Кого заменить?'}));
                if(saved){
                    actions.append(field('small',{textContent:'Выходит: '+saved.name}));
                    const candidates=duel.roster.filter(c=>c.team===saved.config?.teamConfig?.team&&!duel.isRemote(c.id));
                    for(const c of candidates)actions.append(energyLabel(button(c.name+' · № '+c.number,()=>{
                        if(bot('bench-substitute',{incoming:subIncoming,outgoing:c.id}))show('team');
                        else error.textContent='Замена сейчас недоступна.';
                    }),c.id));
                    if(!candidates.length)actions.append(field('small',{textContent:'Нет доступных игроков этой команды.'}));
                }
                actions.append(button('Назад',()=>show('bench')));
            }else if(menu==='lineup'){
                const chosen=new Set();
                actions.append(field('strong',{textContent:'Стартовый состав '+lineupSize+'×'+lineupSize}));
                const hint=field('small',{className:'court-start-hint'});
                const start=button('Начать игру',()=>{if(bot('team-start',[...chosen]))show('team');else error.textContent='Не удалось начать: проверьте готовность игроков и наличие двух колец. Если вы сидите, встаньте.';});
                start.dataset.courtWait='true';start.classList.add('court-start-primary');actions.append(start,hint);
                const controls=[];
                for(const side of ['own','rival']){
                    const members=duel.roster.filter(c=>c.team===side);
                    const limit=lineupSize-(side==='own'?1:0);
                    actions.append(field('strong',{textContent:side==='own'?'Моя команда (вы уже в составе)':'Соперники'}));
                    members.forEach((c,i)=>{
                        const label=field('label',{className:'court-lineup-row'});
                        const check=field('input',{type:'checkbox',checked:i<limit});
                        if(check.checked)chosen.add(c.id);
                        controls.push({check,c});
                        label.append(check,field('span',{textContent:c.name+' · № '+c.number}));actions.append(label);
                        check.addEventListener('change',()=>{if(check.checked)chosen.add(c.id);else chosen.delete(c.id);syncLineup();});
                    });
                }
                function syncLineup(){
                    const own=controls.filter(({c,check})=>c.team==='own'&&check.checked).length;
                    const rival=controls.filter(({c,check})=>c.team==='rival'&&check.checked).length;
                    hint.textContent='Моя команда '+(own+1)+'/'+lineupSize+' · Соперники '+rival+'/'+lineupSize;
                    const valid=own===lineupSize-1&&rival===lineupSize;
                    start.dataset.courtStart=String(valid);start.dataset.courtSelected=[...chosen].join(',');
                    start.disabled=!valid||controls.some(({c,check})=>check.checked&&balls[c.id-1]?.player.arriving);
                    updateScores();
                }
                actions.append(button('Назад',()=>show(lineupSize===5?'basketball':'streetball')));syncLineup();
            }else if(menu==='photos'){
                actions.append(field('strong',{textContent:'Снимки с площадки'}));
                if(latestRecording){
                    actions.append(field('small',{textContent:'Последняя запись · '+durationLabel(latestRecording.duration)}),
                        button('▶ Запись с телефона',()=>{if(recording)throw new Error('Сначала останови текущую запись.');openReplay(latestRecording,true);}),
                        button('▶ Общий ракурс',()=>{if(recording)throw new Error('Сначала останови текущую запись.');openReplay(latestRecording,false);}));
                    const clips=replayClips(latestRecording);
                    if(clips.length)actions.append(button('▶ Шортсы ('+clips.length+')',()=>{if(recording)throw new Error('Сначала останови текущую запись.');openReplay(latestRecording,true,clips);}));

                }else if(!localExperiment)actions.append(field('small',{textContent:'Записей пока нет. Посади бота на скамейку и нажми «Запись».'}));
                const gallery=field('div',{className:'court-photo-gallery'});
                for(const shot of photos()){
                    const thumb=field('button',{type:'button',className:'court-photo-thumb'});
                    thumb.setAttribute('aria-label',shot.caption||'Снимок');
                    thumb.append(field('img',{src:shot.src,alt:shot.caption||'Снимок'}),field('small',{className:'court-photo-caption',textContent:shot.caption||''}),field('small',{className:'court-photo-author',textContent:'Фото: '+(shot.author||duel.nameFor(shot.bot))}));
                    thumb.addEventListener('click',()=>{photoImage.src=shot.src;photoImage.alt=shot.caption||'Снимок';photoCaption.textContent=(shot.caption||'')+' · Фото: '+(shot.author||duel.nameFor(shot.bot));photoOverlay.hidden=false;photoClose.focus();});
                    gallery.append(thumb);
                }
                actions.append(gallery);
                if(!photos().length)actions.append(field('small',{textContent:'Снимков пока нет. Они появятся, когда бот сделает фото.'}));
                actions.append(back);
            }else if(menu==='game'){
                actions.append(button('Стритбол',()=>show('streetball')));
                const basketball=button('Баскетбол 5×5',()=>show('basketball'));basketball.disabled=!duel.fullCourtAvailable;actions.append(basketball);
                if(duel.roster.length&&!duel.started&&!duel.opening)actions.append(button('Совместная тренировка',()=>{if(bot('team-training'))show('team');}));
                actions.append(back);
            }else if(menu==='streetball'||menu==='basketball'){
                for(const size of menu==='basketball'?[5]:[1,2,3]){
                    actions.append(...startOptions(size));
                    const random=button('Случайный состав '+size+'×'+size,()=>{
                        if(duel.mode!=='team'){bot('team',size);}else if(!bot('team-size',size))return;
                        if(bot('team-random'))show('team');
                    });
                    random.disabled=size===5&&!duel.fullCourtAvailable||!!duel.started||!!duel.opening||duel.roster.length+benchRoster().filter(a=>!duel.roster.some(c=>c.id===a.id)).length>=15;actions.append(random);
                }
                actions.append(button('Назад',()=>show('game')));
            }else if(menu==='team'||duel.mode==='team'&&!menu){
                if(duel.paused)actions.append(field('strong',{textContent:'Замена · пауза / разминка'}));
                if(duel.started){
                    const pause=button(duel.timeout?'Тайм-аут идёт':'Тайм-аут (1 минута)',()=>{if(bot('team-timeout')){collapsed=true;render();}});
                    pause.disabled=!!duel.timeout||duel.paused;actions.append(pause);
                }
                if(duel.started||duel.opening||duel.training)actions.append(button('Завершить игру',()=>{if(bot('team-end'))show('team');}));
                if(!duel.started&&!duel.opening){
                    const format=field('select');format.setAttribute('aria-label','Формат игры');
                    for(const size of [1,2,3,...(duel.fullCourtAvailable?[5]:[])])format.append(field('option',{value:String(size),textContent:size+'×'+size}));
                    format.value=String(duel.teamSize);
                    format.addEventListener('change',()=>{if(bot('team-size',Number(format.value)))show('team');});
                    actions.append(format);
                    actions.append(...startOptions(duel.teamSize));
                }else if(duel.opening)actions.append(field('small',{className:'court-start-hint',textContent:duel.opening.id===1?'Розыгрыш владения: возьмите основной мяч и забросьте из-за трёхочковой линии.':'Розыгрыш владения: бросок бота № '+duel.numberFor(duel.opening.id)}));
                const teams=[['own',duel.teamNames.own,duel.capacity('own')],['rival',duel.teamNames.rival,duel.capacity('rival')]];
                for(const [side,label,capacity] of teams){
                    const members=duel.roster.filter(p=>p.team===side);
                    const header=field('strong',{textContent:label+' · '+(members.length+(side==='own'?1:0))+'/'+duel.teamSize});
                    actions.append(header);
                    const teamName=field('input',{type:'text',maxLength:40,value:label,placeholder:'Название команды'});
                    teamName.setAttribute('aria-label',side==='own'?'Название моей команды':'Название соперников');
                    const nameForm=field('form',{className:'app-court-team-form'});
                    nameForm.append(teamName,field('button',{type:'submit',className:'app-court-live-button',textContent:'Сохранить название'}));
                    nameForm.addEventListener('submit',e=>{e.preventDefault();if(bot('team-name',{side,name:teamName.value}))render();});
                    actions.append(nameForm);
                    if(side==='own')actions.append(energyLabel(button('Вы · № '+duel.numberFor(1),()=>show('my-number')),1));
                    for(const member of members){
                        actions.append(energyLabel(button((member.name||duel.nameFor(member.id))+' · № '+member.number+' · '+['Новичок','Средний','Опытный','Профи','Батя в здании'][member.level],()=>{
                            nameBot=member.id;show('bot-actions');
                        }),member.id));
                    }
                }
                const add=button('Добавить игрока',addIndividual);add.disabled=duel.roster.length+benchRoster().filter(a=>!duel.roster.some(c=>c.id===a.id)).length>=15||duel.started||!!duel.opening;
                if(add.disabled)add.title='Составы заполнены';
                actions.append(add);
                if(!duel.started&&!duel.opening){
                    if(duel.roster.length)actions.append(button(duel.training?'Совместная тренировка идёт':'Совместная тренировка',()=>{bot('team-training');render();}));
                    actions.append(button('Игра / случайный состав',()=>show('game')));
                    for(const size of [1,2,3,5].filter(n=>n!==(duel.fullCourtAvailable&&duel.roster.length>=9?5:duel.teamSize)))actions.append(...startOptions(size));
                }else if(duel.opening)actions.append(field('small',{textContent:'Розыгрыш владения · '+(duel.opening.id===1?'Ваш бросок': 'Бросок бота № '+duel.numberFor(duel.opening.id))}));
                if(duel.roster.length)actions.append(button('На скамейку всех',()=>{if(!bot('team-bench-all'))throw new Error('Не для всех игроков нашлось место отдыха.');show('team');}));
                if(duel.roster.length||benchRoster().length)actions.append(dismissButton());

            }else if(menu==='team-side'){
                for(const [side,label,capacity] of [['own','Моя команда',duel.capacity('own')],['rival','Соперник',duel.capacity('rival')]]){
                    const node=button(label,()=>{team=side;editBot=null;show('team-kind');});
                    node.disabled=duel.roster.filter(p=>p.team===side).length>=capacity;actions.append(node);
                }
                actions.append(button('Назад',()=>show('team')));
            }else if(menu==='team-kind'){
                actions.append(button('Бот',()=>show('team-config')));
                const invitation=button('Пригласить игрока',()=>{});
                invitation.disabled=true;invitation.title='Сетевая командная игра с общим мячом пока не поддерживается';
                actions.append(invitation,field('small',{textContent:'Приглашения в командный режим пока недоступны.'}),button('Назад',()=>show('team-side')));
            }else if(menu==='team-config'){
                const member=duel.roster.find(p=>p.id===editBot);
                const old=member??contextConfig(editBot);
                const look={...old,...old?.appearance};
                const form=field('form',{className:'app-court-team-form'});
                const select=(label,choices,value)=>{
                    const wrapper=field('label',{textContent:label});
                    const node=field('select');
                    for(const [key,text] of choices)node.append(field('option',{value:String(key),textContent:text}));
                    node.value=String(value);wrapper.append(node);form.append(wrapper);return node;
                };
                const number=(label,value,min,max)=>{
                    const wrapper=field('label',{className:'app-venue-review-dialog__range'});
                    const head=field('span',{className:'court-range-label',textContent:label});
                    const output=field('output',{textContent:String(value)});head.append(output);
                    const node=field('input',{type:'range',min:String(min),max:String(max),step:'1',value:String(value)});
                    node.setAttribute('aria-label',label);
                    const sync=()=>{output.textContent=node.value;};node.addEventListener('input',sync);node.addEventListener('change',sync);
                    wrapper.append(head,node);form.append(wrapper);return node;
                };
                const sideSelect=select('Команда',[['own','Моя команда'],['rival','Соперники']],old?.team??team);sideSelect.disabled=!!duel.started||!!duel.opening;
                const difficulty=select('Сложность',[[0,'Новичок'],[1,'Средний'],[2,'Опытный'],[3,'Профи'],[4,'Батя в здании']],old?.level??1);
                const fields=[['mid','Средний бросок'],['three','Дальний бросок'],['handling','Ведение'],['defense','Защита'],['stamina','Выносливость'],['speed','Скорость']];
                const preset=[1,4,6,7.5,9];
                const skills=Object.fromEntries(fields.map(([key,label])=>{
                    const input=number(label+' (%)',Math.round((old?.skills?.[key]??preset[Number(difficulty.value)])*10),0,100);
                    return [key,input];
                }));
                if(!old)difficulty.addEventListener('change',()=>Object.values(skills).forEach(input=>{input.value=String(preset[Number(difficulty.value)]*10);input.dispatchEvent(new Event('input'));}));
                const aggression=number('Агрессивность (1–10)',old?.aggression??3,1,10);
                const gender=select('Пол',[['male','Мужской'],['female','Женский']],old?.appearance?.gender??old?.gender??'male');
                const height=number('Рост, см',old?.height??190,old?.virtualMember?100:140,old?.virtualMember?250:230);
                const weight=number('Вес, кг',old?.weight??85,old?.virtualMember?25:45,old?.virtualMember?250:180);
                const jump=number('Прыжок, см',old?.jump??85,30,200);
                const body=select('Телосложение',[['slim','Худощавое'],['normal','Обычное'],['athletic','Атлетическое'],['stocky','Плотное']],old?.body??'athletic');
                const uniforms=[...colorOptions];
                if(team==='own')uniforms.unshift(['same','Как у меня']);
                const uniform=select('Форма',uniforms,old?.uniform??(team==='own'?'same':'mskba_light'));
                const skin=select('Оттенок кожи',[['porcelain','Очень светлый'],['light','Светлый'],['warm','Тёплый'],['tan','Загорелый'],['brown','Смуглый'],['deep','Тёмный']],look.skin_tone??'warm');
                const hair=select('Цвет волос',[['black','Чёрный'],['dark_brown','Тёмно-каштановый'],['brown','Каштановый'],['blond','Светлый'],['ginger','Рыжий'],['gray','Седой']],look.hair_color??'black');
                const hairstyle=select('Причёска',[['male_bald','Лысый'],['male_buzz','Ёжик'],['male_short','Короткие'],['male_curls','Кудри'],['female_ponytail','Хвост'],['female_short','Короткие женские'],['female_bangs','Длинные с чёлкой']],look.hairstyle??'male_short');
                const readOutfit=outfitFields(select,look,gender,false);
                const headwear=select('Головной убор',[['none','Без головного убора'],['cap','Кепка козырьком назад'],['santa','Шапка Санта-Клауса']],look.headwear??'none');
                const beard=select('Борода и усы',[['none','Без бороды'],['short_beard','Короткая борода'],['full_beard','Полная борода'],['goatee','Эспаньолка'],['mustache','Усы']],look.facial_hair??'none');
                const syncGender=()=>{
                    const female=gender.value==='female';
                    for(const option of hairstyle.options)option.disabled=female?!option.value.startsWith('female_'):!option.value.startsWith('male_');
                    if(hairstyle.selectedOptions[0]?.disabled)hairstyle.value=female?'female_ponytail':'male_short';
                    beard.closest('label').hidden=female;beard.disabled=female;if(female)beard.value='none';
                };
                gender.addEventListener('change',syncGender);syncGender();
                const botName=field('input',{type:'text',maxLength:32,value:old?.name??'',placeholder:'Случайное имя'});
                const nameLabel=field('label',{textContent:'Имя'});nameLabel.append(botName);form.append(nameLabel);
                const jersey=field('input',{type:'text',inputMode:'numeric',maxLength:2,pattern:'[0-9]{1,2}',value:old?.number??'',placeholder:'Случайный'});
                const jerseyLabel=field('label',{textContent:'Номер на форме'});jerseyLabel.append(jersey);form.append(jerseyLabel);
                const warning=field('small');form.append(warning);
                const submit=field('button',{type:'submit',className:'app-court-live-button',textContent:old?'Сохранить':'Добавить бота'});
                form.append(submit);
                const readValues=()=>({team:sideSelect.value,gender:gender.value,level:Number(difficulty.value),aggression:Number(aggression.value),height:Number(height.value),weight:Number(weight.value),jump:Number(jump.value),body:body.value,uniform:uniform.value,number:jersey.value,name:botName.value,skin_tone:skin.value,hair_color:hair.value,hairstyle:hairstyle.value,...readOutfit(),headwear:headwear.value,facial_hair:beard.value,skills:Object.fromEntries(Object.entries(skills).map(([k,input])=>[k,Number(input.value)/10]))});
                const initial=readValues();
                form.addEventListener('submit',e=>{
                    e.preventDefault();
                    if(!form.reportValidity())return;
                    const values=readValues();
                    const changes=old?botChanges(initial,values):values;
                    const mode=!old?'team-add':member?'team-update':'context-update';
                    if(!Object.keys(changes).length||bot(mode,{id:old?.id,...changes}))show(old&&!member?'bot-actions':'team');
                    else warning.textContent='Номер занят или недопустим.';
                });
                const heading=field('strong',{textContent:old?'Настройки игрока':'Добавить игрока'});
                const cancel=button('Отмена',()=>show(contextConfig(editBot)?'bot-actions':'team'));
                configDialog.replaceChildren(heading,form);
                if(old&&!contextConfig(editBot)&&!duel.isRemote(old.id))configDialog.append(button('На скамейку',()=>{if(bot('team-remove',old.id))show('team');}));
                configDialog.append(cancel);
                if(!configDialog.open)configDialog.showModal();
                actions.append(button('Назад к составу',()=>show('team')));
            }else if(menu==='performance'){
                const current=getPerformance?.()??{mode:'medium',show:false};
                const select=field('select');select.setAttribute('aria-label','Качество графики');
                for(const [value,text] of [['auto','Автоматический'],['eco','Низкое качество · 30 FPS'],['medium','Среднее качество · 30 FPS'],['high','Высокое качество · 60 FPS'],['max','Максимальное качество']])select.append(field('option',{value,textContent:text}));
                select.value=current.mode;
                const checkbox=field('input',{type:'checkbox',checked:current.show});
                const label=field('label',{className:'app-court-perf-setting'});label.append(checkbox,document.createTextNode(' Показывать FPS и нагрузку'));
                const note=field('small');
                note.setAttribute('role','status');
                function describe(state){
                    note.textContent=state?.settingsSaved===false
                        ?'Не удалось сохранить выбор. После перезагрузки настройки могут измениться.'
                        :state?.restartRequired
                            ?'Часть настроек применится при следующем открытии зала. Можно доиграть без перезагрузки.'
                            :'Низкое качество экономит заряд и упрощает лица. В остальных режимах лица детализированы на любой дистанции.';
                }
                describe(current);
                const change=()=>{setPerformance?.(select.value,checkbox.checked);describe(getPerformance?.());};
                select.addEventListener('change',change);checkbox.addEventListener('change',change);
                actions.append(field('strong',{textContent:'Производительность'}),select,label,note);
                if(controlDiagnostics){
                    const report=controlDiagnostics('report');
                    const summary=field('small',{textContent:report?('Замер: '+report.activeSeconds+' с · '+(report.fps??'—')+' FPS · фото: '+report.photos):'Расширенный замер выключен. Для сравнения играйте 5 минут в одном режиме.'});
                    actions.append(summary);
                    if(current.diagnosticsRunning)actions.append(button('Завершить замер',()=>{controlDiagnostics('stop');rendered='';render();}));
                    else actions.append(button('Начать новый замер',()=>{controlDiagnostics('start');closeMenu();}));
                    if(report)actions.append(button('Скопировать отчёт',async()=>{
                        const value=JSON.stringify(controlDiagnostics('report'),null,2);
                        try{await navigator.clipboard.writeText(value);summary.textContent='Отчёт скопирован.';}
                        catch{const area=field('textarea',{readOnly:true,value});area.rows=8;actions.append(area);area.focus();area.select();}
                    }));
                    actions.append(field('small',{textContent:'GPU-время доступно только при поддержке браузером. Температура, энергопотребление и байты видеопамяти не измеряются.'}));
                }
                actions.append(back);
            }else if(menu==='bot'){
                const select=field('select');select.setAttribute('aria-label','Сложность бота');
                ['Новичок','Средний','Опытный','Профи','Батя в здании'].forEach((text,i)=>select.append(field('option',{value:String(i),textContent:text})));
                select.value=String(duel.level);
                select.addEventListener('change',()=>{if(duel.mode)bot(duel.mode,Number(select.value));});
                const play=mode=>{bot(mode,Number(select.value));show('');};
                actions.append(button('Имя · '+duel.nameFor(2),()=>{nameBot=2;show('bot-name');}),select,button('Только защищаться',()=>play('defense')),button('Полноценная игра',()=>play('full')),button('Совместная тренировка',()=>play('partner')));
                if(duel.mode)actions.append(button('На скамейку',()=>play(null)),dismissButton(2),dismissButton());
                actions.append(back);
            }else if(menu==='online'){
                if(viewer){
                    const mode=field('select');mode.setAttribute('aria-label','Тип приглашения');
                    mode.append(field('option',{value:'shared',textContent:'Общая ссылка · 2 игрока'}),field('option',{value:'individual',textContent:'Индивидуальные ссылки'}));
                    const cap=field('select');cap.setAttribute('aria-label','Количество игроков');
                    cap.append(field('option',{value:'2',textContent:'2 игрока'}),field('option',{value:'3',textContent:'3 игрока'}));cap.hidden=true;
                    mode.addEventListener('change',()=>cap.hidden=mode.value==='shared');
                    actions.append(mode,cap,button('Создать игру и ссылку',async()=>{
                        await start(mode.value,Number(cap.value));menu='';await invite();
                    }));
                }else actions.append(button('Войти для онлайн-игры',auth));
                actions.append(back);
            }else if(menu==='add'){
                actions.append(button('Добавить индивидуально',addIndividual));
                if(networkEnabled&&!practice&&!localHost)actions.append(button('Пригласить игрока',()=>show('online')));
                if(networkEnabled&&!game&&activityOptOut&&viewer)actions.append(button('Начать трансляцию',()=>{activityOptOut=false;return startActivity();}));
                if(localHost)actions.append(field('small',{textContent:'Другие пользователи могут прислать запрос на вход.'}),button('Остановить трансляцию',async()=>{
                    activityOptOut=true;epoch++;const result=await command('leave');epoch++;joined=false;accept(result.game);
                }));
                actions.append(back);
            }else{
                if(duel.mode==='team'&&!duel.started&&!duel.opening&&duel.roster.length>=9&&duel.fullCourtAvailable)actions.append(...startOptions(5));
                if(duel.mode)actions.append(button('Состав',()=>show('team')));
                actions.append(button('Игра',()=>show('game')),button('Добавить игрока',()=>show('add')),button('Мой номер · '+duel.numberFor(1)+(balls[0]?.player.numberLocked?' 🔒':''),()=>show('my-number')));
                if(practice)actions.append(button('Вернуться к трансляции',()=>{practice=false;accept(game);refresh();}));
            }
            if(menu!=='performance'&&getPerformance)actions.append(button('Производительность',()=>show('performance')));
            if(menu!=='lockers'&&lockerRoster().length)actions.append(button('Раздевалки ('+lockerRoster().reduce((n,r)=>n+r.people.length,0)+')',()=>show('lockers')));
            if(menu!=='bench'&&benchRoster().length)actions.append(button('На скамейке ('+benchRoster().length+')',()=>show('bench')));
            if(menu!=='photos'){
                const album=button('Снимки ('+(photos().length+(latestRecording?1:0))+')',()=>show('photos'));
                album.dataset.courtPhotos='true';actions.append(album);
            }
            updateScores();return;
        }
        if(worldMode()){
            if(guest()){
                actions.append(field('small',{textContent:'Управляй своим игроком в режиме со спины или от первого лица.'}),button('Выйти из матча',async()=>{activityOptOut=true;epoch++;const result=await command('leave');epoch++;joined=false;guestStop();accept(result.game);}));
                return;
            }
            if(viewer&&isMember)actions.append(button(game.owner?'Вернуться к своей игре':'Войти в матч',join));
            else if(viewer&&game.players.length<game.capacity){const ask=button(game.requested?'Запрос отправлен':'Запросить вход',askJoin);ask.disabled=!!game.requested;actions.append(ask);}
            else if(!viewer)actions.append(button('Войти для участия',auth));else actions.append(field('small',{textContent:'Все места заняты'}));
            return;
        }
        if(!member)actions.append(button('Тренироваться отдельно',()=>{practice=true;accept(game);balls.forEach(ball=>ball.resetLocal(true));}));
        if(member){
            if(game.owner&&game.mode!=='request'&&game.players.length<game.capacity)actions.append(button('Добавить игрока',invite));
            actions.append(button(game.owner?'Завершить игру':'Выйти из игры',async()=>{activityOptOut=true;epoch++;const result=await command('leave');epoch++;joined=false;accept(result.game);}));
        }else if(viewer&&!isMember&&game.players.length<game.capacity&&game.mode==='request'){
            const ask=button(game.requested?'Запрос отправлен':'Запросить вход',askJoin);ask.disabled=!!game.requested;actions.append(ask);
        }else if(viewer&&(isMember||game.players.length<game.capacity&&(game.mode==='shared'||invitedGame===game.id&&invitation))){
            actions.append(button(isMember?'Вернуться в игру':invitedGame===game.id&&invitation?'Присоединиться':'Запросить вход',isMember||invitedGame===game.id&&invitation?join:askJoin));
        }else if(!viewer&&game.players.length<game.capacity&&(game.mode==='shared'||invitedGame===game.id&&invitation)){
            actions.append(button('Войти в аккаунт',auth));signup();
        }else status.textContent+=' · '+(game.players.length>=game.capacity?'Все места заняты':'По приглашению');
    }
    let refreshTimer=null;
    const unsubscribe=networkEnabled?subscribePublic('court-game.'+courtId,'.court.game.changed',event=>{
        if(event.control){
            if(game?.id===event.id&&hosting()&&game.mode==='hosted')receiveControl(event.control);
            return;
        }
        if(event.activity){
            if(game?.id===event.id&&worldMode()){
                if(!hosting()&&!practice){showActivity(event.activity);render();}
                return;
            }
            if(reading||refreshTimer)return;
        }
        if(event.frame&&game?.id===event.id){
            const player=game.players.find(p=>p.ballId===event.frame.ballId&&(!event.membership||p.membership===event.membership));
            if(player){
                if(!player.state||event.frame.sequence>player.state.sequence)player.state=event.frame;
                if(!practice&&own()?.ballId!==player.ballId){
                    if(event.frames?.length)balls[player.ballId-1]?.applyRemoteBatch(event.frames);
                    else balls[player.ballId-1]?.applyRemote(event.frame);
                }
                render();request();return;
            }
        }
        if(!refreshTimer)refreshTimer=setTimeout(()=>{refreshTimer=null;refresh();},150);
    }):()=>{};
    let lastPoll=0;const poll=localExperiment?null:setInterval(()=>{const now=Date.now();if(!document.hidden&&now-lastPoll>=(!networkEnabled?15000:game&&realtimeState()!=='connected'?(hosting()&&game.mode==='hosted'?350:1000):game?15000:10000)){lastPoll=now;refresh();}},350);
    const stream=networkEnabled?setInterval(()=>send(),125):null;
    const sync=()=>{
        const next=root.classList.contains('is-expanded')&&isCourtGameActive();
        if(next===expanded)return;
        expanded=next;if(expanded)activityOptOut=false;
        if(!networkEnabled){
            if(expanded){replayBadge.hidden=true;resetForGame();}
            else{
                menu='';collapsed=true;closePhoto();
                if(recording)finishRecording().catch(()=>{});
                resetForGame();
                if(latestRecording)setReplay(latestRecording);
                replayBadge.hidden=!latestRecording;
                refreshReplay();
            }
            render();request();return;
        }
        if(!expanded){practice=false;menu="";collapsed=true;closePhoto();}
        if(!expanded&&joined){
            if(worldMode())command('leave').catch(()=>{});guestStop();inputActions=[];
            joined=false;clearCapture();
        }
        syncScene();render();refresh();
    };
    const observer=new MutationObserver(sync);
    const leaveActivity=()=>{
        if(localExperiment)return;
        if(!networkEnabled){
            // Only already acknowledged chunks can be safely finalized on unload.
            if(recording?.count>=2&&!recording.stopping)fetch(base+'/command',{method:'POST',credentials:'same-origin',keepalive:true,headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content||''},body:JSON.stringify({action:'replay_finish',recording:recording.id})}).catch(()=>{});
            return;
        }
        if(!worldMode()||!own())return;
        fetch(base+'/command',{method:'POST',credentials:'same-origin',keepalive:true,headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content||''},body:JSON.stringify({action:'leave',id:game.id,tab})}).catch(()=>{});
    };
    window.addEventListener('pagehide',leaveActivity);
    window.addEventListener('hashchange',sync);
    observer.observe(root,{attributes:true,attributeFilter:['class']});
    expanded=root.classList.contains('is-expanded')&&isCourtGameActive();
    render();if(!networkEnabled){if(expanded)queueMicrotask(resetForGame);refreshReplay();}else refresh().then(()=>{try{const key='mskba:court-game:join:'+courtId;if(viewer&&expanded&&game&&sessionStorage.getItem(key)===game.id){sessionStorage.removeItem(key);join().catch(e=>error.textContent=e.message);}}catch{}});
    return {capture,guestMove,guestStop,guestGather,guestCall,guestAction,toggleMenu,closeMenu,get menuOpen(){return expanded&&!collapsed;},collapseForPlay(){if(expanded&&!credentialShown&&!collapsed&&!configDialog.open){collapsed=true;syncToggle();request();}},benchChanged(){render();request();},photosChanged(){if(menu==='photos')render();else{const album=actions.querySelector('[data-court-photos]');if(album)album.textContent='Снимки ('+(photos().length+(latestRecording?1:0))+')';}request();},botMenu(id){if(expanded&&(contextConfig(id)||duel.isBot(id)||benchRoster().some(a=>a.id===id))){onMenuOpen();collapsed=false;nameBot=id;menu='bot-actions';render();menuClose.focus({preventScroll:true});}},
        dispose(){leaveActivity();window.removeEventListener('pagehide',leaveActivity);window.removeEventListener('hashchange',sync);disposed=true;clearTimeout(refreshTimer);clearInterval(poll);clearInterval(stream);observer.disconnect();unsubscribe();window.removeEventListener('keydown',escapePhoto,true);recordBadge.remove();replayBadge.remove();photoOverlay.remove();configDialog.remove();toggle.remove();panel.remove();}};
}
