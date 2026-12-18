// The same server-backed RSVP and contextual onboarding as the event page.
// No polling, no client-only participation state, no HTML from server strings.
export const answerLabels={left:'Не пойду',tentative:'Надо подумать',confirmed:'Решил пойти'};
export function statisticActions(event){
    return event?.open?Object.keys(answerLabels).filter(status=>status!==event.answer):[];
}
export function createStatisticDialog(stage,request,{viewerGender=()=>null,onDecision=()=>{},visit=null,fetcher=globalThis.fetch?.bind(globalThis),navigate=url=>location.assign(url)}={}){
    const panel=document.createElement('section');panel.className='court-statistic-dialog';panel.hidden=true;
    panel.setAttribute('aria-label','Разговор со статистом');stage.append(panel);
    let epoch=0,controller=null,content=null,event=null,pending=false,speaker='';
    const female=()=>viewerGender()==='female';
    const labelFor=status=>status==='confirmed'&&female()?'Решила пойти':answerLabels[status];
    const node=(tag,text,parent=panel)=>{const el=document.createElement(tag);el.textContent=text;parent.append(el);return el;};
    const button=(label,fn,parent=panel)=>{const b=node('button',label,parent);b.type='button';b.disabled=pending;b.addEventListener('click',fn);return b;};
    function close(){
        if(panel.hidden)return;
        epoch++;controller?.abort();controller=null;content=event=null;pending=false;speaker='';
        panel.hidden=true;panel.replaceChildren();request();
    }
    function layout(message){
        panel.replaceChildren();
        const header=node('div','');header.className='court-statistic-header';
        node('strong',speaker?speaker+' (статист):':'Статист:',header);
        const x=button('×',close,header);x.setAttribute('aria-label','Завершить разговор');x.disabled=false;if(panel.classList?.contains?.('embedded'))x.hidden=true;
        const text=node('p',message);text.setAttribute('role','status');
        return text;
    }
    function showEvent(item){
        event=item;render();
    }
    function render(message=null){
        if(panel.hidden)return;
        if(!content){layout(message??'Уточняю информацию…');return;}
        if(content.context==='advertising'){layout(content.text);return;}
        if(!event){
            layout(message??(content.events.length?'Какое мероприятие тебя интересует?':'Пока нет актуальных мероприятий.'));
            for(const item of content.events)button(item.title+' · '+item.time+(item.court?' · '+item.court:''),()=>showEvent(item));
            return;
        }
        const text=message??(event.answer&&event.open?(female()?'Неужели передумала насчет мероприятия?':'Неужели передумал насчет мероприятия?'):
            event.text+(event.open?' Планируешь прийти?':' Запись уже закрыта.'));
        layout(text);
        const actions=node('div','');actions.className='court-statistic-actions';
        for(const status of statisticActions(event))button(labelFor(status),()=>submit(status),actions);
        if(content.events.length>1)button('Другие мероприятия',()=>{event=null;render();});
    }
    const csrf=()=>document.querySelector('meta[name="csrf-token"]')?.content??'';
    const localUrl=raw=>{const u=new URL(raw,location.origin);if(u.origin!==location.origin)throw Error('Недопустимый адрес');return u.href;};
    async function submit(status){
        if(pending||!statisticActions(event).includes(status))return;
        onDecision(status);
        const ownEpoch=epoch;pending=true;render('Сохраняю ответ…');
        try{
            const url=localUrl(content.ready?event.participationUrl:event.onboardingUrl);
            const payload=content.ready?{status}:{kind:'event_rsvp',status};
            if(!content.ready&&visit){
                await visit.flush();
                if(epoch!==ownEpoch)return;
                if(visit.id)payload.court_visit=visit.id;
            }
            const response=await fetcher(url,{method:content.ready?'PATCH':'POST',credentials:'same-origin',headers:{
                Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf()
            },body:JSON.stringify(payload),signal:controller.signal});
            const data=await response.json().catch(()=>({}));
            if(epoch!==ownEpoch)return;
            if(!response.ok)throw Error(data.message||'Не удалось сохранить ответ. Попробуй ещё раз.');
            if(content.ready){
                if(data.status!==status)throw Error('Сервер не подтвердил ответ.');
                visit?.action(({confirmed:'going',tentative:'thinking',left:'declined'})[status],Number(event.id));
                event.answer=status;pending=false;render('Ответ сохранён: «'+labelFor(status)+'».');request();
            }else{
                const target=localUrl(data.url);
                if(epoch===ownEpoch)navigate(target);
            }
        }catch(e){if(epoch!==ownEpoch)return;pending=false;render(e.message||'Не удалось сохранить ответ.');request();}
    }
    async function open(name,embedded=null){
        if(!panel.hidden)return;
        const ownEpoch=++epoch;controller=new AbortController();content=null;event=null;pending=false;speaker=String(name??'').trim();
        if(embedded){embedded.append(panel);panel.classList.add('embedded');}
        panel.hidden=false;render();request();
        if(!embedded)visit?.action('dialog');
        try{
            // The authorized /3d route handles the explicitly requested JSON
            // projection, not a second page or a background network service.
            const url=new URL(location.pathname,location.origin);url.searchParams.set('court_statistic','1');
            const response=await fetcher(url.href,{credentials:'same-origin',headers:{Accept:'application/json'},signal:controller.signal});
            if(!response.ok)throw Error('Информация пока недоступна.');
            const data=await response.json();
            if(epoch!==ownEpoch)return;
            content=data;
            if(data.context==='event'&&data.events.length===1)event=data.events[0];
            render();request();
        }catch(e){if(epoch===ownEpoch){layout(e.message||'Информация пока недоступна.');request();}}
    }
    return {open,close,observe(target){if(!target?.statistic)close();},get active(){return !panel.hidden;},dispose(){close();panel.remove();}};
}
