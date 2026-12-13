import {subscribePublic,realtimeState} from '../../../js/realtime.js';

export function createCourtLive({stage,root,courtId,viewer,balls,request,setLive,bot,duel,photos=()=>[],benchRoster=()=>[],benchCanPass=()=>false,restingFrames=()=>[],setHosted=()=>{},receiveControl=()=>{}}){
    let menu='',team='own',editBot=null,collapsed=false,nameBot=2;
    const base='/court-games/'+courtId;
    const tabKey='mskba:court-game:tab:'+courtId;
    let tab=crypto.randomUUID();try{tab=sessionStorage.getItem(tabKey)||tab;sessionStorage.setItem(tabKey,tab);}catch{}
    let game=null,joined=false,expanded=false,disposed=false,sending=false,reading=false,dirty=false,sequence=0,lastSent='',lastTime=0;
    let pending=[],lastCapture=0,lastCaptured='',lastFrameTime=0;
    let activitySequence=0,activitySent='',activityAt=0,activitySending=false,activityRetryAt=0,activityFailures=0,activityStarting=false,activityOptOut=false,activitySlotKey='',waitingJoin=false,joining=false,requestingJoin=false;
    function clearCapture(){pending=[];lastCapture=0;lastCaptured='';lastFrameTime=0;}
    const url=new URL(location.href);
    const invitation=url.searchParams.get('game_invite'),invitedGame=url.searchParams.get('game_id');
    let invitationPrompt=!!invitedGame,credentialShown=false,practice=false,epoch=0;
    const panel=document.createElement('section');panel.className='app-court-live-panel';
    const title=document.createElement('strong');title.textContent='Игра';title.hidden=true;
    const status=document.createElement('div');status.className='app-court-live-status';
    const roster=document.createElement('div');roster.className='app-court-live-roster';
    const actions=document.createElement('div');actions.className='app-court-live-actions';
    const error=document.createElement('div');error.setAttribute('role','status');error.className='app-court-live-error';
    const toggle=document.createElement('button');toggle.type='button';toggle.className='app-court-live-button court-menu-toggle';
    const body=document.createElement('div');body.className='court-menu-body';
    body.append(title,status,roster,actions,error);panel.append(toggle,body);stage.append(panel);
    const photoOverlay=document.createElement('div');photoOverlay.className='court-photo-overlay';photoOverlay.hidden=true;
    photoOverlay.setAttribute('role','dialog');photoOverlay.setAttribute('aria-label','Снимок бота');
    const photoImage=document.createElement('img');photoImage.alt='Снимок с телефона бота';
    const photoClose=document.createElement('button');photoClose.type='button';photoClose.textContent='×';photoClose.setAttribute('aria-label','Закрыть снимок');photoClose.className='app-court-live-button';
    const photoCard=document.createElement('figure');photoCard.className='court-photo-card';
    const photoCaption=document.createElement('figcaption');
    photoCard.append(photoImage,photoCaption);photoOverlay.append(photoCard,photoClose);stage.append(photoOverlay);
    function closePhoto(){photoOverlay.hidden=true;photoImage.removeAttribute('src');}
    photoClose.addEventListener('click',closePhoto);
    photoOverlay.addEventListener('click',e=>{if(e.target===photoOverlay)closePhoto();});
    function escapePhoto(e){if(e.code==='Escape'&&!photoOverlay.hidden){e.stopPropagation();closePhoto();}}
    window.addEventListener('keydown',escapePhoto,true);
    function syncToggle(){
        toggle.hidden=!expanded||credentialShown;
        body.hidden=collapsed&&expanded&&!credentialShown;
        toggle.textContent=collapsed?'☰ Меню':'⌃ Свернуть меню';
        toggle.setAttribute('aria-expanded',String(!collapsed));
        toggle.setAttribute('aria-label',collapsed?'Развернуть меню':'Свернуть меню');
        panel.classList.toggle('is-collapsed',collapsed&&expanded&&!credentialShown);
    }
    toggle.addEventListener('click',()=>{collapsed=!collapsed;syncToggle();request();});
    function button(text,handler){
        const node=document.createElement('button');node.type='button';node.textContent=text;node.className='app-court-live-button';
        node.addEventListener('click',async()=>{
            if(!expanded||location.hash!=='#game')return;
            error.textContent='';node.disabled=true;
            try{await handler();}catch(e){error.textContent=e.message;}finally{node.disabled=false;}
        });return node;
    }
    function field(tag,options={}){const node=document.createElement(tag);Object.assign(node,options);return node;}
    async function api(path='',data=null){
        const response=await fetch(base+path,{cache:'no-store',credentials:'same-origin',headers:{
            Accept:'application/json','X-Requested-With':'XMLHttpRequest','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content||'',
            ...(data?{'Content-Type':'application/json'}:{})},...(data?{method:'POST',body:JSON.stringify(data)}:{})});
        const body=await response.json().catch(()=>({}));
        if(!response.ok)throw new Error(Object.values(body.errors||{}).flat()[0]||body.message||'Не удалось выполнить действие.');
        return body;
    }
    const command=(action,extra={})=>api('/command',{action,tab,id:game?.id,...extra});
    function own(){return !practice&&joined&&expanded&&location.hash==='#game'?game?.players.find(p=>p.own):null;}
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
        if(!['shot','pass','behindPass','stepBack','jump','fakePass','block','steal','defend','feint'].includes(type))return;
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
        if(key!==activitySlotKey||remoteControl){
            activitySlotKey=key;
            setLive({id:game.id,activity:true,hosted:game.mode==='hosted',remoteControl,match:activity.match,capacity:7,ownBall:null,players:slots});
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
            else {activitySlotKey='';setLive({id:game.id,activity:true,capacity:7,ownBall:null,players:[]});}
        }else{
            setHosted([]);activitySlotKey='';
            setLive(game&&!practice?{id:game.id,capacity:game.capacity,ownBall:own()?.ballId??null,players:game.players}:null);
        }
    }
    async function startActivity(){
        if(!expanded||!viewer||game||activityStarting||activityOptOut||disposed||practice)return;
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
        const match=duel.mode==='team'&&duel.teamRim?{rim:duel.teamRim.toArray().map(round),score:[duel.teamScore.own,duel.teamScore.rival],size:duel.teamSize,opening:duel.opening?.id??0,checking:duel.checking,started:duel.started}:null;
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
        if(invitedGame===game.id){url.searchParams.delete('game_invite');url.searchParams.delete('game_id');history.replaceState(history.state,'',url.pathname+url.search+'#game');}
    }
    async function start(mode,capacity){
        epoch++;const data=await command('start',{mode,capacity});epoch++;joined=true;practice=false;game=data.game;sequence=0;lastSent='';clearCapture();
        balls[0].resetLocal(true);accept(data.game);send(true);
    }
    function capture(force=false){
        updateScores();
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
        trigger.dataset.authTrigger='';trigger.dataset.authRedirect=location.pathname+location.search+'#game';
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
    function updateScores(){roster.querySelectorAll('b').forEach((node,i)=>{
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
        const canHostTeam=game?.activity?.mode==='team'&&!!game.activity.match&&game.activity.slots.some(s=>s.actor&&!s.rest&&s.frame.ballId>1&&s.frame.ballId<7);
        const key=JSON.stringify([expanded,practice,menu,duel.mode,duel.teamSize,duel.roster,duel.started,duel.opening,duel.numberFor(1),duel.nameFor(2),nameBot,benchRoster().map(a=>[a.id,a.name,a.returning,a.seated,a.standing,a.holding]),menu==='bench'?benchCanPass():null,team,editBot,menu==='photos'?photos()[0]?.id:null,game?.id,game?.mode,game?.owner,game?.capacity,game?.players.map(p=>[p.ballId,p.name,p.avatar,p.online,p.own]),joined,invitationPrompt,game?.requested,game?.requests?.map(r=>[r.id,r.name]),game?.activity?.mode,game?.activity?.slots?.filter(s=>s.actor).length,game?.activity?.match?.score]);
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
            const show=next=>{menu=next;render();};
            const back=button('Назад',()=>show(''));
            if(menu==='bot-name'){
                const form=field('form',{className:'app-court-team-form'});
                const label=field('label',{textContent:'Имя бота'});
                const input=field('input',{type:'text',maxLength:32,value:duel.nameFor(nameBot),placeholder:'Случайное имя'});
                label.append(input);form.append(label,field('button',{type:'submit',className:'app-court-live-button',textContent:'Сохранить'}));
                form.addEventListener('submit',e=>{e.preventDefault();if(bot('bot-name',{id:nameBot,name:input.value}))show(benchRoster().some(a=>a.id===nameBot)?'bench':'bot');});
                actions.append(form,back);
            }else if(menu==='my-number'){
                const form=field('form',{className:'app-court-team-form'});
                const label=field('label',{textContent:'Номер на форме'});
                const input=field('input',{type:'text',inputMode:'numeric',maxLength:2,pattern:'[0-9]{1,2}',value:duel.numberFor(1),placeholder:'Случайный'});
                label.append(input);form.append(label,field('button',{type:'submit',className:'app-court-live-button',textContent:'Сохранить'}));
                const warning=field('small');form.append(warning);
                form.addEventListener('submit',e=>{e.preventDefault();if(!form.reportValidity())return;if(bot('number',input.value))show(duel.mode==='team'?'team':'');else warning.textContent='Выберите свободный номер от 01 до 99.';});
                actions.append(form,back);
            }else if(menu==='bench'){
                actions.append(field('strong',{textContent:'На скамейке'}));
                for(const a of benchRoster()){
                    const label=(a.name||duel.nameFor(a.id))+(a.returning?' · возвращается':a.seated?' · сидит':a.standing?' · отдыхает':' · идёт отдыхать');
                    actions.append(button(label,()=>{nameBot=a.id;show('bot-name');}));
                    const backToCourt=button('Вернуть на площадку',()=>{bot('bench-return',a.id);render();});
                    backToCourt.disabled=a.returning||!!duel.mode&&duel.mode!==a.config?.mode;
                    actions.append(backToCourt);
                    if(a.resting&&!a.returning){
                        const pass=button(a.holding?'Мяч у бота':'Пас · '+(a.name||duel.nameFor(a.id)),()=>bot('bench-pass',a.id));
                        pass.disabled=a.holding||!benchCanPass();actions.append(pass);
                    }
                }
                actions.append(back);
            }else if(menu==='photos'){
                actions.append(field('strong',{textContent:'Снимки с площадки'}));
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
                actions.append(button('Стритбол',()=>show('streetball')),back);
            }else if(menu==='streetball'){
                actions.append(button('2×2',()=>{bot('team',2);show('team');}),button('3×3',()=>{bot('team',3);show('team');}),button('Назад',()=>show('game')));
            }else if(menu==='team'||duel.mode==='team'&&!menu){
                const teams=[['own','Моя команда',duel.capacity('own')],['rival','Соперники',duel.capacity('rival')]];
                for(const [side,label,capacity] of teams){
                    const members=duel.roster.filter(p=>p.team===side);
                    const header=field('strong',{textContent:label+' · '+(members.length+(side==='own'?1:0))+'/'+duel.teamSize});
                    actions.append(header);
                    if(side==='own')actions.append(button('Вы · № '+duel.numberFor(1),()=>show('my-number')));
                    for(const member of members){
                        actions.append(button((member.name||duel.nameFor(member.id))+' · № '+member.number+' · '+['Новичок','Средний','Опытный','Профи','Батя в здании'][member.level]+' · '+member.height+' см / '+member.weight+' кг',()=>{
                            team=side;editBot=member.id;show('team-config');
                        }));
                    }
                }
                const add=button('Добавить игрока',()=>show('team-side'));add.disabled=duel.roster.length>=duel.teamSize*2-1;
                if(add.disabled)add.title='Составы заполнены';
                actions.append(add);
                if(!duel.started&&!duel.opening){
                    if(!add.disabled)actions.append(button('Случайный состав',()=>{bot('team-random');render();}));
                    const start=button('Начать игру',()=>{bot('team-start');render();});start.disabled=!add.disabled;actions.append(start);
                }else if(duel.opening)actions.append(field('small',{textContent:'Розыгрыш владения · '+(duel.opening.id===1?'Ваш бросок': 'Бросок бота № '+duel.numberFor(duel.opening.id))}));
                actions.append(button('На скамейку всех',()=>{bot(null);show('');}));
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
                const old=duel.roster.find(p=>p.id===editBot);
                const form=field('form',{className:'app-court-team-form'});
                const select=(label,choices,value)=>{
                    const wrapper=field('label',{textContent:label});
                    const node=field('select');
                    for(const [key,text] of choices)node.append(field('option',{value:String(key),textContent:text}));
                    node.value=String(value);wrapper.append(node);form.append(wrapper);return node;
                };
                const number=(label,value,min,max)=>{
                    const wrapper=field('label',{textContent:label});
                    const node=field('input',{type:'number',value:String(value),min:String(min),max:String(max),required:true});
                    wrapper.append(node);form.append(wrapper);return node;
                };
                const difficulty=select('Сложность',[[0,'Новичок'],[1,'Средний'],[2,'Опытный'],[3,'Профи'],[4,'Батя в здании']],old?.level??1);
                const height=number('Рост, см',old?.height??190,140,230);
                const weight=number('Вес, кг',old?.weight??85,45,180);
                const body=select('Телосложение',[['slim','Худощавое'],['normal','Обычное'],['athletic','Атлетическое'],['stocky','Плотное']],old?.body??'athletic');
                const uniforms=[['street_black','Чёрная'],['mskba_light','Светлая'],['city_night','Фиолетовая']];
                if(team==='own')uniforms.unshift(['same','Как у меня']);
                const uniform=select('Форма',uniforms,old?.uniform??(team==='own'?'same':'mskba_light'));
                const botName=field('input',{type:'text',maxLength:32,value:old?.name??'',placeholder:'Случайное имя'});
                const nameLabel=field('label',{textContent:'Имя'});nameLabel.append(botName);form.append(nameLabel);
                const jersey=field('input',{type:'text',inputMode:'numeric',maxLength:2,pattern:'[0-9]{1,2}',value:old?.number??'',placeholder:'Случайный'});
                const jerseyLabel=field('label',{textContent:'Номер на форме'});jerseyLabel.append(jersey);form.append(jerseyLabel);
                const warning=field('small');form.append(warning);
                const submit=field('button',{type:'submit',className:'app-court-live-button',textContent:old?'Сохранить':'Добавить бота'});
                form.append(submit);
                form.addEventListener('submit',e=>{
                    e.preventDefault();
                    if(!form.reportValidity())return;
                    if(bot('team-add',{id:editBot??undefined,team,level:Number(difficulty.value),height:Number(height.value),weight:Number(weight.value),body:body.value,uniform:uniform.value,number:jersey.value,name:botName.value}))show('team');
                    else warning.textContent='Номер занят или недопустим.';
                });
                actions.append(form);
                if(old)actions.append(button('На скамейку',()=>{bot('team-remove',old.id);show('team');}));
                actions.append(button('Назад',()=>show(old?'team':'team-kind')));
            }else if(menu==='bot'){
                const select=field('select');select.setAttribute('aria-label','Сложность бота');
                ['Новичок','Средний','Опытный','Профи','Батя в здании'].forEach((text,i)=>select.append(field('option',{value:String(i),textContent:text})));
                select.value=String(duel.level);
                select.addEventListener('change',()=>{if(duel.mode)bot(duel.mode,Number(select.value));});
                const play=mode=>{bot(mode,Number(select.value));show('');};
                actions.append(button('Имя · '+duel.nameFor(2),()=>{nameBot=2;show('bot-name');}),select,button('Только защищаться',()=>play('defense')),button('Полноценная игра',()=>play('full')),button('Совместная тренировка',()=>play('partner')));
                if(duel.mode)actions.append(button('На скамейку',()=>play(null)));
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
                actions.append(button('Бот',()=>show('bot')));
                if(!practice&&!localHost)actions.append(button('Пригласить игрока',()=>show('online')));
                if(!game&&activityOptOut&&viewer)actions.append(button('Начать трансляцию',()=>{activityOptOut=false;return startActivity();}));
                if(localHost)actions.append(field('small',{textContent:'Другие пользователи могут прислать запрос на вход.'}),button('Остановить трансляцию',async()=>{
                    activityOptOut=true;epoch++;const result=await command('leave');epoch++;joined=false;accept(result.game);
                }));
                actions.append(back);
            }else{
                if(duel.mode)actions.append(button(duel.mode==='partner'?'Бот · тренировка':duel.mode==='full'?'Бот · игра':'Бот · защита',()=>show('bot')));
                actions.append(button('Игра',()=>show('game')),button('Добавить игрока',()=>show('add')),button('Мой номер · '+duel.numberFor(1),()=>show('my-number')));
                if(practice)actions.append(button('Вернуться к трансляции',()=>{practice=false;accept(game);refresh();}));
            }
            if(menu!=='bench'&&benchRoster().length)actions.append(button('На скамейке ('+benchRoster().length+')',()=>show('bench')));
            if(menu!=='photos'){
                const album=button('Снимки ('+photos().length+')',()=>show('photos'));
                album.dataset.courtPhotos='true';actions.append(album);
            }
            return;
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
    const unsubscribe=subscribePublic('court-game.'+courtId,'.court.game.changed',event=>{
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
    });
    let lastPoll=0;const poll=setInterval(()=>{const now=Date.now();if(!document.hidden&&now-lastPoll>=(game&&realtimeState()!=='connected'?(hosting()&&game.mode==='hosted'?350:1000):game?15000:10000)){lastPoll=now;refresh();}},350);
    const stream=setInterval(()=>send(),125);
    const sync=()=>{
        const next=root.classList.contains('is-expanded')&&location.hash==='#game';
        if(next===expanded)return;
        expanded=next;if(expanded)activityOptOut=false;
        if(!expanded){practice=false;menu="";collapsed=false;closePhoto();}
        if(!expanded&&joined){
            if(worldMode())command('leave').catch(()=>{});guestStop();inputActions=[];
            joined=false;clearCapture();
        }
        syncScene();render();refresh();
    };
    const observer=new MutationObserver(sync);
    const leaveActivity=()=>{
        if(!worldMode()||!own())return;
        fetch(base+'/command',{method:'POST',credentials:'same-origin',keepalive:true,headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content||''},body:JSON.stringify({action:'leave',id:game.id,tab})}).catch(()=>{});
    };
    window.addEventListener('pagehide',leaveActivity);
    window.addEventListener('hashchange',sync);
    observer.observe(root,{attributes:true,attributeFilter:['class']});
    expanded=root.classList.contains('is-expanded')&&location.hash==='#game';
    render();refresh().then(()=>{try{const key='mskba:court-game:join:'+courtId;if(viewer&&expanded&&game&&sessionStorage.getItem(key)===game.id){sessionStorage.removeItem(key);join().catch(e=>error.textContent=e.message);}}catch{}});
    return {capture,guestMove,guestStop,guestGather,guestCall,guestAction,benchChanged(){render();request();},photosChanged(){if(menu==='photos')render();else{const album=actions.querySelector('[data-court-photos]');if(album)album.textContent='Снимки ('+photos().length+')';}request();},botMenu(){if(duel.mode&&expanded){collapsed=false;menu=duel.mode==='team'?'team':'bot';render();}},
        dispose(){leaveActivity();window.removeEventListener('pagehide',leaveActivity);window.removeEventListener('hashchange',sync);disposed=true;clearTimeout(refreshTimer);clearInterval(poll);clearInterval(stream);observer.disconnect();unsubscribe();window.removeEventListener('keydown',escapePhoto,true);photoOverlay.remove();panel.remove();}};
}
