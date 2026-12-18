import {shortDate} from './public-date.js';
import {queryFor,periods} from './court-desk-time.js';


const days=['Понедельник','Вторник','Среда','Четверг','Пятница','Суббота','Воскресенье'];
const topics={address:'Какой здесь адрес?',hours:'Когда открыт зал?',nearby:'Какие площадки рядом?',
    favorite:'Добавить в избранное',event:'Как провести мероприятие?',rent:'Как арендовать зал?',slots:'Когда зал свободен?'};
const node=(tag,text='')=>Object.assign(document.createElement(tag),{textContent:text});
function button(parent,label,click){
    const b=node('button',label);
    b.type='button';
    b.className='app-court-live-button';
    b.onclick=click;
    parent.append(b);
    return b;
}
function link(parent,label,url){
    const target=new URL(url,document.baseURI);
    if(!url.startsWith('#') && (target.origin!==location.origin || !['https:','http:'].includes(target.protocol)))return;
    const a=node('a',label);
    a.href=target.href;
    a.target='_blank';
    a.rel='noopener noreferrer';
    parent.append(a);
}
async function request(url,body,signal){
    const headers={Accept:'application/json','X-Requested-With':'XMLHttpRequest'};
    if(body){
        headers['Content-Type']='application/json';
        headers['X-CSRF-TOKEN']=document.querySelector('meta[name=csrf-token]')?.content||'';
    }
    const response=await fetch(url,{headers,method:body?'POST':'GET',body:JSON.stringify(body),
        credentials:'same-origin',cache:'no-store',signal});
    const result=await response.json().catch(()=>null);
    if(!response.ok||!result)throw Error(result?.message||'Не удалось получить ответ. Попробуй ещё раз.');
    return result;
}

export function mountCourtDesk(root,court,api=request){
    import('./court-desk.css').catch(()=>{});
    const endpoint='/court-games/'+Number(court)+'/desk';
    const panel=node('section');
    panel.className='court-desk';
    panel.hidden=true;
    panel.role='dialog';
    const header=node('header'), title=node('strong'), main=node('div'), footer=node('footer');
    main.setAttribute('aria-live','polite');
    header.append(title);
    button(header,'×',()=>close()).setAttribute('aria-label','Закрыть диалог');
    const back=button(footer,'К началу разговора',()=>go('home'));
    panel.append(header,main,footer);
    root.append(panel);
    let read, info, state, key, speaker, version=0, busy=false;
    const emit=op=>root.dispatchEvent(new CustomEvent('court:action',{detail:{op}}));
    function save(){
        if(!key)return;
        try{sessionStorage.setItem(key,JSON.stringify(state));}catch{}
    }
    function close(){
        if(panel.hidden)return;
        save();
        version++;
        read?.abort();
        panel.hidden=true;
        emit('end_dialog');
        speaker?.onClose?.();
    }
    function go(branch){
        speaker?.resetAnnouncement?.();
        state.branch=branch;
        save();
        render();
    }
    function field(parent,label,name,type,values){
        const wrap=node('label',label);
        const input=node(values?'select':'input');
        if(values)for(const [v,t] of Object.entries(values))input.add(new Option(t,v));
        else input.type=type;
        input.name=name;
        input.value=state[name]??'';
        input.oninput=()=>{
            state[name]=input.value;
            if(['title','type'].includes(name))delete state.requestId;
            if(['date','start','end','until','scope'].includes(name))state.checked=false;
            save();
            parent.querySelector('section')?.replaceChildren();
        };
        wrap.append(input);
        parent.append(wrap);
        return input;
    }
    function error(e){
        if(e.name==='AbortError')return;
        if(key)back.hidden=false;
        const message=node('p',e.message||'Нет ответа.');
        message.role='alert';
        main.replaceChildren(message);
        button(main,'Попробовать снова',render);
    }
    async function render(){
        const token=++version;
        read?.abort();
        read=new AbortController();
        const get=url=>api(url,undefined,read.signal);
        const valid=()=>token===version&&!panel.hidden;
        main.replaceChildren(node('p','Секунду…'));
        main.scrollTop=0;
        back.hidden=true;
        try{
            if(!info){
                const data=await get(endpoint);
                if(!valid())return;
                info=data;
                key='mskba:desk:'+court+':'+(info.viewer??'guest');
                let memory;
                try{memory=JSON.parse(sessionStorage.getItem(key));}catch{}
                state={branch:'home',date:info.today,scope:Object.keys(info.scopes)[0],type:Object.keys(info.types)[0],...memory};
                if(!Object.hasOwn(info.scopes,state.scope))state.scope=Object.keys(info.scopes)[0];
                if(state.date<info.today){state.date=info.today;state.until='';state.checked=false;}
                if(!Object.hasOwn(topics,state.branch)&&state.branch!=='announcement')state.branch='home';
            }
            const branch=state.branch;
            back.hidden=branch==='home';
            main.replaceChildren();
            const say=text=>main.append(node('p',text));
            const choice=(label,next)=>button(main,label,()=>go(next));
            const schedule=()=>link(main,'Открыть страницу зала и расписание ↗',info.courtUrl);
            if(branch==='home'){
                say('Что хочешь узнать?');
                if(speaker.announcement)choice(speaker.topic||'Про ближайшее мероприятие','announcement');
                for(const [next,label] of Object.entries(topics))choice(label,next);
                return;
            }
            if(branch==='announcement'){
                if(speaker.announcement)speaker.announcement(main,()=>go('home'),close);
                else say('Сейчас объявлений нет.');
                return;
            }
            say(topics[branch]);
            if(branch==='address'){
                say(info.name+' · '+info.room);
                say(info.address||'Адрес пока не указан.');
                link(main,'Открыть площадку ↗',info.venueUrl);
            }
            if(branch==='hours'){
                const data=await get(endpoint+'?hours=1');
                if(!valid())return;
                const pick=field(main,'Выбери день','weekday',null,{'':'Вся неделя',...Object.fromEntries(days.map((d,i)=>['d'+i,d]))});
                pick.onchange=render;
                say('Обычный график · '+info.zone);
                data.hours.forEach((list,i)=>{
                    if(!state.weekday||state.weekday==='d'+i)say(days[i]+' — '+(list===null?'график не указан':list.join(', ')||'выходной'));
                });
                choice('Проверить конкретную дату','slots');
            }
            if(branch==='nearby'){
                const {nearby}=await get(endpoint+'?nearby=1');
                if(!valid())return;
                if(!nearby)say('Координаты площадки пока не указаны.');
                else if(!nearby.length)say('В радиусе 10 км других площадок не нашлось.');
                else{
                    say('До 10 км по прямой от этой площадки');
                    for(const item of nearby){
                        link(main,item.name+' · '+(item.km<1?Math.round(item.km*1000)+' м':item.km.toLocaleString('ru')+' км')+' ↗',item.url);
                        if(item.address)say(item.address);
                    }
                }
            }
            if(branch==='favorite'){
                const payload={type:'venue',id:info.venue};
                const res=await get(info.statusUrl+'?'+new URLSearchParams(payload));
                if(!valid())return;
                if(res.state==='active')say('«'+info.name+'» уже в избранном.');
                else{
                    const add=button(main,'Добавить «'+info.name+'»',async()=>{
                        if(busy)return;
                        busy=add.disabled=true;
                        try{
                            const result=await api(info.favoriteUrl,{...payload,action:'add'});
                            if(result.state!=='active')throw Error('Не удалось добавить площадку.');
                            if(valid())add.replaceWith(node('p','Готово! Площадка в избранном.'));
                        }catch(e){if(valid())error(e);}finally{busy=false;}
                    });
                }
            }
            if(branch==='rent'){
                say('Выбери дату и свободное время в расписании зала. Если доступна аренда, проверь условия и подтверди заявку. Для интервалов по запросу дождись ответа площадки.');
                choice('Узнать занятость','slots');
                schedule();
            }
            if(branch==='slots'){
                if(!Object.keys(info.scopes).length){say('Занятость этого зала нужно уточнить у площадки.');schedule();return;}
                say('Время по зоне '+info.zone+'. Выбери дату или до 9 дней. Без времени покажу весь день, с одним временем — интервал, в который оно попадает.');
                const form=node('form');
                main.append(form);
                if(Object.keys(info.scopes).length>1)field(form,'Часть зала','scope',null,info.scopes);
                const date=field(form,'Дата','date','date');
                date.min=info.today;date.required=true;
                field(form,'По дату включительно','until','date').min=info.today;
                field(form,'Время','start','time');
                field(form,'До','end','time');
                const submit=button(form,'Проверить');
                submit.type='submit';
                const out=node('section');
                form.append(out);
                let revision=0;
                form.addEventListener('input',()=>{revision++;});
                form.onsubmit=async e=>{
                    e.preventDefault();
                    const current=++revision;
                    submit.disabled=true;
                    out.replaceChildren(node('p','Проверяю расписание…'));
                    try{
                        const query=queryFor(info,state);
                        state.checked=true;save();
                        const result=await get(info.scheduleUrl+'?'+query);
                        if(!valid()||revision!==current)return;
                        out.replaceChildren();
                        if(!result.days.length)out.append(node('p','Расписание пока недоступно.'));
                        for(const day of result.days){
                            out.append(node('strong',shortDate(day.date)));
                            const rows=periods(day,state);
                            if(!rows.length)out.append(node('p','Нет данных на это время.'));
                            for(const row of rows)out.append(node('p',row.start+'–'+row.end+' · '+row.status));
                        }
                        out.scrollIntoView({block:'nearest'});
                    }catch(e){if(valid()&&current===revision)out.replaceChildren(node('p',e.message));}
                    finally{submit.disabled=false;}
                };
                schedule();
                if(state.checked)form.requestSubmit();
            }
            if(branch==='event'){
                say('Создай черновик, укажи время и условия участия, затем опубликуй его. Аренду нужно оформить отдельно.');
                if(!info.viewer){
                    const login=button(main,'Войти на портал');
                    login.dataset.authTrigger='';
                    login.dataset.authRedirect=location.pathname+location.search+location.hash;
                    return;
                }
                if(state.created){
                    say('Черновик готов. Открой его, чтобы закончить оформление.');
                    link(main,'Открыть мероприятие ↗',state.created);
                    button(main,'Создать ещё одно',()=>{
                        for(const prop of ['created','title','requestId'])delete state[prop];
                        go('event');
                    });
                    return;
                }
                say(info.name+' · '+info.room);
                const form=node('form');
                main.append(form);
                field(form,'Формат','type',null,info.types);
                const name=field(form,'Название','title','text');
                name.required=true;name.minLength=2;name.maxLength=150;
                const create=button(form,'Создать черновик мероприятия');
                create.type='submit';
                form.onsubmit=async e=>{
                    e.preventDefault();
                    if(busy)return;
                    const draft=state, savedKey=key;
                    if(!draft.requestId)draft.requestId=crypto.randomUUID();
                    save();
                    const body={event_request_id:draft.requestId,venue_id:info.venue,venue_court_id:info.court,
                        type:draft.type,title:name.value.trim()};
                    busy=true;
                    for(const input of form.elements)input.disabled=true;
                    try{
                        const result=await api(info.draftUrl,body);
                        if(!result.event_url)throw Error('Ссылка на черновик не получена.');
                        draft.created=result.event_url;
                        if(savedKey===key && state.requestId===draft.requestId){state.created=draft.created;save();
                            if(!valid()&&!panel.hidden&&state.branch==='event')render();
                        }
                        else if(!key)try{sessionStorage.setItem(savedKey,JSON.stringify(draft));}catch{}
                        if(valid())render();
                    }catch(e){if(valid())error(e);}finally{busy=false;}
                };
            }
        }catch(e){if(valid())error(e);}
    }
    function open(person={}){
        if(!panel.hidden)return;
        speaker=person;
        title.textContent=(person.name||'Статист')+(person.name?' (статист)':'')+':';
        panel.setAttribute('aria-label',title.textContent);
        panel.hidden=false;
        info=key=null;
        emit('dialog');
        render();
    }
    const enter=e=>open(e.detail);
    root.addEventListener('court:talk',enter);
    root.addEventListener('court:exit',close);
    root.addEventListener('court:leave-desk',close);
    panel.onkeydown=e=>{
        e.stopPropagation();
        if(e.key==='Escape'){e.preventDefault();close();}
    };
    return {open,close,get active(){return !panel.hidden;},dispose(){
        root.removeEventListener('court:talk',enter);
        root.removeEventListener('court:exit',close);
        root.removeEventListener('court:leave-desk',close);
        version++;read?.abort();panel.remove();
    }};
}
