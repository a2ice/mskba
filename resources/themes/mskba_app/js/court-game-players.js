import {createShotProgress} from './court-game-shot-progress.js';
import {createLocalShotProgress} from './court-local-progress.js';
const labels={three:'Трёхочковые',mid:'Средние',speed:'Скорость',jump:'Прыжок, см'};
function element(tag,className,text){
    const node=document.createElement(tag);node.className=className;
    if(text!=null)node.textContent=text;
    return node;
}
function avatar(player){
    const node=element('span','app-court-player-avatar');
    node.innerHTML='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg>';
    if(player.avatar){
        const img=document.createElement('img');img.alt='';img.src=player.avatar;
        img.addEventListener('load',()=>node.querySelector('svg')?.remove());
        img.addEventListener('error',()=>img.remove());node.append(img);
    }
    return node;
}

// Holds only local game-session data. No player profile writes, no camera state.
export function createCourtPlayerPanel(stage,players,balls,request,courtId=null,changeKit=null,{localExperiment=false}={}){
    let resetKit=()=>{};
    const cards=new Map(),assignments=new Map(),snapshots=new Map();
    const overridden=new Set(),controls=new Map();
    let progressStatus=null;
    const progressFactory=localExperiment?(id,initial,onSkills,onStatus)=>createLocalShotProgress(id,players[0].id,initial,onSkills,onStatus):createShotProgress;
    const progress=courtId&&players[0]?.id?progressFactory(courtId,players[0].skills,values=>{
        const current=snapshots.get(players[0].id);
        for(const key of ['three','mid','freeThrow']){
            if(overridden.has(key)||values[key]==null)continue;
            current[key]=values[key];
            const control=controls.get(key);
            if(control){control.input.value=String(values[key]);control.value.textContent=String(values[key]);}
        }
        request();
    },message=>{if(progressStatus)progressStatus.textContent=message;}):null;
    const panel=element('div','app-court-player-panel');
    const toggle=element('button','app-court-live-button court-player-toggle','Характеристики');
    toggle.type='button';
    const body=element('div','court-player-body');
    let collapsed=false;
    function syncCollapse(){
        body.hidden=collapsed;
        toggle.setAttribute('aria-expanded',String(!collapsed));
        toggle.textContent=collapsed?'⌄ Характеристики':'⌃ Характеристики';
    }
    toggle.addEventListener('click',()=>{collapsed=!collapsed;syncCollapse();request();});
    panel.append(toggle,body);syncCollapse();
    const pool=element('div','app-court-player-pool');
    pool.setAttribute('aria-label','Свободные мячи');
    let active=0,dragged=null,live=false,savedAssignments=null;
    const valid=index=>Number.isInteger(index)&&index>=0&&index<balls.length;
    const select=index=>{if(valid(index)){active=index;balls[index].select();}};
    function render(){
        for(const [id,card] of cards){
            const index=assignments.get(id);
            card.assignmentNote.textContent=live?'Характеристики вашего игрока':'Характеристики действуют на все ваши броски и дриблинг';
            if(index==null){
                card.slot.classList.remove('has-ball');card.prompt.hidden=false;card.release.hidden=true;
            }else{
                card.slot.classList.add('has-ball');card.prompt.hidden=true;card.release.hidden=false;
                card.slot.insertBefore(balls[index].hud,card.release);
            }
        }
        balls.forEach((ball,index)=>{
            if(![...assignments.values()].includes(index))pool.append(ball.hud);
        });
        pool.classList.toggle('is-empty',![...pool.children].some(node=>!node.hidden&&node.style.display!=='none'));
        request();
    }
    function assign(id,index){
        if(live||index>1||!cards.has(id)||!valid(index)||[...assignments].some(([owner,n])=>owner!==id&&n===index))return;
        assignments.set(id,index);select(index);render();
    }
    function release(id){if(live)return;assignments.delete(id);render();}
    function dropIndex(event){
        const value=event.dataTransfer?.getData('application/x-mskba-court-ball');
        return value&&/^\d+$/.test(value)?Number(value):dragged;
    }
    function dropZone(node,receive){
        node.addEventListener('dragover',event=>{if(dragged!==null){event.preventDefault();event.dataTransfer.dropEffect='move';node.classList.add('is-drop-target');}});
        node.addEventListener('dragleave',()=>node.classList.remove('is-drop-target'));
        node.addEventListener('drop',event=>{
            event.preventDefault();node.classList.remove('is-drop-target');
            const index=dropIndex(event);if(valid(index))receive(index);
        });
    }
    for(const player of players.slice(0,3)){
        const id=player.id;
        if(cards.has(id))continue;
        const skills={...player.skills,jump:player.build?.jump??85};snapshots.set(id,skills);
        const card=element('section','app-court-player-card');
        const header=element('div','app-court-player-header');
        const title=element('strong','app-court-player-name',player.name||'Игрок');
        header.append(avatar(player),title);card.append(header);
        const fields=element('div','app-court-player-skills');
        for(const [key,label] of Object.entries(labels)){
            const field=element('label','app-court-player-skill');
            const caption=element('span','app-court-player-caption',label);
            const value=element('output','app-court-player-value',skills[key]??'—');
            if(player.canOverride){
                const range=document.createElement('input');range.type='range';range.min='0';range.max='10';range.step='.001';
                if(key==='jump'){range.min=30;range.max=200;range.step=1;}
                range.value=skills[key]??5;range.setAttribute('aria-label',label);
                if(skills[key]==null)range.title='Нет данных. Изменение действует только в этой игре.';
                if(player.id===players[0]?.id)controls.set(key,{input:range,value});
                range.addEventListener('input',()=>{
                    if(player.id===players[0]?.id)overridden.add(key);
                    skills[key]=Number(range.value);value.textContent=String(skills[key]);value.classList.add('is-overridden');
                    value.title='Временная настройка текущей игры';range.title=value.title;
                });
                field.append(caption,range,value);
            }else{
                const meter=document.createElement('meter');meter.min=0;meter.max=key==='jump'?200:10;meter.value=skills[key]??0;
                meter.hidden=skills[key]==null;meter.setAttribute('aria-label',label);
                if(player.id===players[0]?.id)controls.set(key,{input:meter,value});
                field.append(caption,meter,value);
            }
            if(skills[key]==null)value.title='Нет данных';
            fields.append(field);
        }
        if(Object.keys(labels).some(key=>skills[key]==null))fields.append(element('small','app-court-player-note','— нет данных'));
        if(player.canOverride)fields.append(element('small','app-court-player-note','Изменения только для этой игры'));
        if(changeKit&&player.appearance?.projects?.length){
            const kit=element('select','app-court-live-button');
            kit.setAttribute('aria-label','Форма в этой игре');
            kit.style.width='100%';
            const option=(title,value)=>{
                const item=element('option','',title);
                item.value=value;kit.append(item);
            };
            resetKit=()=>{
                kit.replaceChildren();
                option('Форма игрока','default');
                for(const project of player.appearance.projects)option(project.name,project.url);
                if(player.appearance.kit)option('Как на аватаре','');
            };
            resetKit();
            kit.addEventListener('change',()=>changeKit(kit.value==='default'?player.appearance.kit:kit.value));
            fields.append(kit);
        }
        const assignmentNote=element('small','app-court-player-note','Характеристики действуют на все ваши броски и дриблинг');fields.append(assignmentNote);
        if(progress&&player.id===players[0]?.id){
            progressStatus=element('small','app-court-player-note','');progressStatus.setAttribute('role','status');
            fields.append(element('small','app-court-player-note','Навыки броска растут в виртуальной игре. Ручная настройка не учитывается в прокачке.'),progressStatus);
        }
        card.append(fields);
        const slot=element('div','app-court-player-slot');
        const prompt=element('button','app-court-player-assign','Выбрать мяч');prompt.type='button';
        prompt.title='Перетащите плашку мяча или выберите мяч и нажмите сюда';
        prompt.addEventListener('click',()=>assign(id,active));
        const returnButton=element('button','app-court-player-release','×');returnButton.type='button';returnButton.title='Вернуть мяч в список свободных';
        returnButton.setAttribute('aria-label',returnButton.title);returnButton.addEventListener('click',()=>release(id));
        slot.append(prompt,returnButton);dropZone(slot,index=>assign(id,index));
        card.append(slot);body.append(card);
        cards.set(id,{slot,prompt,release:returnButton,assignmentNote});
    }
    body.append(pool);stage.append(panel);
    balls.forEach((ball,index)=>{
        ball.hud.classList.add('is-assignable');ball.hud.draggable=true;
        ball.hud.addEventListener('dragstart',event=>{
            if(live||index>1){event.preventDefault();return;}
            dragged=index;event.dataTransfer.effectAllowed='move';
            event.dataTransfer.setData('application/x-mskba-court-ball',String(index));ball.hud.classList.add('is-dragging');
        });
        ball.hud.addEventListener('dragend',()=>{
            dragged=null;ball.hud.classList.remove('is-dragging');
            panel.querySelectorAll('.is-drop-target').forEach(node=>node.classList.remove('is-drop-target'));
        });
    });
    dropZone(pool,index=>{for(const [id,n] of assignments)if(n===index)release(id);});
    // Default only once; releasing or changing the ball is an explicit choice.
    if(cards.has(players[0]?.id)&&balls.length)assignments.set(players[0].id,0);
    render();
    progress?.initialize?.();
    return {
        select:index=>{if(valid(index))active=index;},
        skills:index=>{
            if(!live)return snapshots.get(players[0]?.id)??null;
            for(const [id,n] of assignments)if(n===index)return snapshots.get(id);
            return null;
        },
        resetKit:()=>resetKit(),
        shotRecorder:index=>{
            if(!progress)return null;
            const id=players[0]?.id;
            if(live&&assignments.get(id)!==index)return null;
            const excluded=new Set(overridden);
            return attempt=>{if(!excluded.has(attempt.kind)&&!excluded.has(attempt.aimedKind))progress.record({kind:attempt.kind,cap:attempt.cap,made:attempt.made});};
        },
        setLive:(state,expanded)=>{
            if(state&&!live)savedAssignments=new Map(assignments);
            if(!state&&live){assignments.clear();for(const [id,index] of savedAssignments??[])assignments.set(id,index);}
            live=!!state;
            if(state){
                assignments.clear();
                const id=players[0]?.id;
                if(id!=null&&state.ownBall)assignments.set(id,state.ownBall-1);
            }
            panel.hidden=!expanded||!!state&&!state.ownBall;
            panel.style.display=panel.hidden?'none':'flex';
            pool.style.display=live?'none':'flex';
            render();
            for(const card of cards.values()){card.release.hidden=live||!assignments.size;card.prompt.hidden=live||assignments.size>0;}
            balls.forEach(ball=>ball.hud.draggable=!live);
        },
        dispose:()=>{progress?.dispose();panel.remove();},
        inspect:()=>[...assignments].map(([playerId,index])=>({playerId,ballId:index+1,skills:{...snapshots.get(playerId)}}))
    };
}
