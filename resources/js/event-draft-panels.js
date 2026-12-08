import {sectionActivationLine,visibleContentBottom,activeSectionAt,isDocumentEnd} from './components/section-scrollspy.js';

// The quick date uses the existing event wall-clock timezone, not the device timezone.
export function draftQuickDate(now=new Date(),timeZone='Europe/Moscow'){
    const parts=Object.fromEntries(new Intl.DateTimeFormat('en-CA',{
        timeZone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23',
    }).formatToParts(now).map(({type,value})=>[type,value]));
    const tomorrow=Number(parts.hour)===23&&Number(parts.minute)>=30;
    const day=new Date(Date.UTC(Number(parts.year),Number(parts.month)-1,Number(parts.day)+(tomorrow?1:0)));
    return {date:day.toISOString().slice(0,10),label:tomorrow?'Завтра':'Сегодня'};
}

// The example is a wall-clock suggestion only; it is never a submitted value.
export function draftDateTimePlaceholder(now=new Date()){
    // The device's local timezone is intentional: server/event timezone is not
    // the user's clock. Only the placeholder uses local time, not starts_at.
    const suggested=new Date(now.getTime()+3600000);
    const pad=value=>String(value).padStart(2,'0');
    return {date:pad(suggested.getDate())+'.'+pad(suggested.getMonth()+1)+'.'+suggested.getFullYear(),
        time:pad(suggested.getHours())+':'+pad(suggested.getMinutes())};
}

// Visible date/time controls share the existing starts_at API value.
export function mountDraftStartFields(root,{now=()=>new Date()}={}){
    const group=root.querySelector('[data-draft-schedule-fields]');
    if(!group)return;
    const date=group.querySelector('[data-draft-date]'),time=group.querySelector('[data-draft-time]'),start=group.querySelector('[data-draft-start-value]');
    let updatingParts=false;
    const datePlaceholder=group.querySelector('[data-draft-date-placeholder]'),timePlaceholder=group.querySelector('[data-draft-time-placeholder]');
    const timeZone=()=>group.dataset?.draftTimezone||'Europe/Moscow';
    function refreshPlaceholders(){
        if(!datePlaceholder&&!timePlaceholder)return;
        const example=draftDateTimePlaceholder(now());
        for(const [field,placeholder,text] of [[date,datePlaceholder,example.date],[time,timePlaceholder,example.time]]){
            if(!placeholder)continue;
            placeholder.hidden=Boolean(field.value);
            placeholder.querySelector('[data-draft-placeholder-text]').textContent=text;
        }
    }
    function requirements(){date.required=Boolean(time.value);time.required=false;const button=group.querySelector('[data-draft-today]');if(button)button.hidden=Boolean(date.value);refreshPlaceholders();}
    function fromStart(){date.value=start.value.slice(0,10);time.value=start.value.slice(11,16);requirements();}
    function fromParts(){
        requirements();
        start.value=date.value?(time.value?date.value+'T'+time.value:date.value):'';
        updatingParts=true;
        try{start.dispatchEvent(new Event('input',{bubbles:true}));}finally{updatingParts=false;}
    }
    for(const control of [date,time]){control.addEventListener('input',fromParts);control.addEventListener('change',fromParts);}
    const quickDate=group.querySelector('[data-draft-today]');
    const refresh=()=>{
        refreshPlaceholders();
        const current=draftQuickDate(now(),timeZone());
        if(quickDate){quickDate.textContent=current.label;quickDate.hidden=Boolean(date.value);}
        return current;
    };
    if(quickDate){
        refresh();
        quickDate.addEventListener('click',()=>{
            date.value=refresh().date;
            date.dispatchEvent(new Event('input',{bubbles:true}));
            time.focus();
        });
        quickDate.addEventListener('focus',refresh);
    }
    // Refresh suggestions when a modal stays mounted or the day changes.
    if(quickDate||datePlaceholder||timePlaceholder){
        for(const field of [date,time])field.addEventListener('focus',refresh);
        if(typeof window!=='undefined'){
            window.addEventListener('focus',refresh);
            const timer=window.setInterval(()=>{
                if(!group.isConnected){window.clearInterval(timer);window.removeEventListener('focus',refresh);return;}
                refresh();
            },1000);
        }
    }
    // External calendar selection still writes the canonical starts_at field.
    start.addEventListener('input',()=>{if(!updatingParts)fromStart();});
    fromStart();
}

function mountDraftNavigation(root,panels,footer,reveal){
    const nav=root.querySelector('[data-draft-nav]');
    if(!nav)return;
    const links=[...nav.querySelectorAll('[data-draft-nav-target]')];
    const targets=links.map(link=>panels.find(panel=>panel.dataset.draftPanel===link.dataset.draftNavTarget));
    let scheduled=false;
    function update(){
        scheduled=false;
        const bounds=nav.getBoundingClientRect();
        root.style.setProperty('--draft-nav-height',Math.ceil(bounds.height)+'px');
        const threshold=sectionActivationLine(bounds.bottom,visibleContentBottom(window,document,footer));
        const active=activeSectionAt(targets,threshold,isDocumentEnd(window,document));
        links.forEach((link,i)=>{if(targets[i]===active)link.setAttribute('aria-current','location');else link.removeAttribute('aria-current');});
        const link=links[targets.indexOf(active)];
        if(link&&nav.scrollWidth>nav.clientWidth&&(link.offsetLeft<nav.scrollLeft||link.offsetLeft+link.offsetWidth>nav.scrollLeft+nav.clientWidth))nav.scrollTo({left:Math.max(0,link.offsetLeft-8),behavior:'auto'});
    }
    function schedule(){if(!scheduled){scheduled=true;requestAnimationFrame(update);}}
    links.forEach((link,i)=>link.addEventListener('click',event=>{if(!targets[i])return;event.preventDefault();reveal(targets[i]);}));
    window.addEventListener('scroll',schedule,{passive:true});
    window.addEventListener('resize',schedule,{passive:true});
    let headerFrame=null;
    window.addEventListener('mskba:header-visibility',()=>{
        const deadline=performance.now()+340;
        if(headerFrame!==null)cancelAnimationFrame(headerFrame);
        function follow(){schedule();headerFrame=performance.now()<deadline?requestAnimationFrame(follow):null;}
        headerFrame=requestAnimationFrame(follow);
    });
    for(const panel of panels)panel.addEventListener('toggle',schedule);
    if(typeof ResizeObserver!=='undefined'){const observer=new ResizeObserver(schedule);observer.observe(nav);observer.observe(footer);observer.observe(root);}
    update();
}

// Interaction only; caller owns persistence, authorization, and publication.
export function mountEventDraftPanels(root,{saveSection,publish,saveDraft=null,check=null,initialCheck=false}){
    mountDraftStartFields(root);
    const panels=[...root.querySelectorAll('[data-draft-panel]')];
    const footer=root.querySelector('[data-draft-footer]');
    const publishButton=footer.querySelector('[data-draft-publish]');
    const globalError=footer.querySelector('[data-draft-global-error]');
    const saveDraftButton=root.querySelector('[data-draft-save-all]');
    const notice=root.parentElement?.querySelector('[data-draft-notice]');
    let checking=false, checkTimer, revision=0;
    const controlSelector='input:not([type=hidden]),select,textarea,button[data-draft-error-field]';
    let busy=false, errorSerial=0;
    const scrollOptions=()=>({block:'start',behavior:window.matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth'});
    const errorKey=field=>field.dataset.draftErrorField||field.name||'';
    const controls=panel=>[...panel.querySelectorAll(controlSelector)].filter(el=>!el.disabled&&!el.closest('[hidden]'));
    const clearError=field=>{
        const id=field.dataset.draftErrorId;
        if(!id)return;
        document.getElementById(id)?.remove();
        const described=(field.getAttribute('aria-describedby')||'').split(/\s+/).filter(x=>x&&x!==id);
        if(described.length)field.setAttribute('aria-describedby',described.join(' '));else field.removeAttribute('aria-describedby');
        field.removeAttribute('aria-invalid');delete field.dataset.draftErrorId;
    };
    const showError=(field,message)=>{
        clearError(field);
        for(let parent=field.parentElement;parent;parent=parent.parentElement){if(parent.tagName==='DETAILS')parent.open=true;if(parent.dataset?.draftPanel)break;}
        const error=document.createElement('small');error.className='error';error.id='event-draft-error-'+(++errorSerial);error.textContent=message;
        (field.closest('.field-group,.check-label,.quick-event-dialog__field')||field.parentElement).append(error);
        field.dataset.draftErrorId=error.id;
        field.setAttribute('aria-invalid','true');
        field.setAttribute('aria-describedby',[field.getAttribute('aria-describedby'),error.id].filter(Boolean).join(' '));
    };
    const syncError=panel=>{panel.querySelector('[data-draft-panel-error]').hidden=!panel.querySelector('[data-draft-error-id]')&&panel.querySelector('[data-draft-request-error]').hidden;};
    const saved=(panel,yes)=>{panel.querySelector('[data-draft-saved]').hidden=!yes;};
    const requestError=(panel,message='',scroll=true)=>{
        if(message)panel.open=true;
        const node=panel.querySelector('[data-draft-request-error]');
        node.textContent=message;node.hidden=!message;syncError(panel);
        if(message&&scroll)requestAnimationFrame(()=>{
            const rect=node.getBoundingClientRect?.(),footerRect=footer.getBoundingClientRect();
            const top=root.querySelector('[data-draft-nav]')?.getBoundingClientRect().bottom??0;
            if(rect&&(rect.top<top||rect.bottom>Math.min(window.innerHeight,footerRect.top>0?footerRect.top:window.innerHeight)))node.scrollIntoView({block:'center',behavior:scrollOptions().behavior});
        });
    };
    const failureMessage=(error,fallback)=>error?.userFacing?error.message:fallback;
    const globalMessage=(message='')=>{globalError.textContent=message;globalError.hidden=!message;};
    const reveal=(panel,field)=>{
        panel.open=true;
        requestAnimationFrame(()=>{
            if(field){field.focus({preventScroll:true});field.scrollIntoView(scrollOptions());}
            else panel.scrollIntoView(scrollOptions());
        });
    };
    mountDraftNavigation(root,panels,footer,reveal);
    const validate=(panel,forPublication=false)=>{
        for(const field of controls(panel)){
            if(!field.checkValidity()||(forPublication&&field.dataset.publishRequired!==undefined&&!field.value.trim())){
                showError(field,field.validationMessage||'Заполните это поле для публикации.');
            }else if(field.dataset.draftErrorId)clearError(field);
        }
        syncError(panel);
        return panel.querySelector('[data-draft-error-id]');
    };
    function updateNotice(messages=[]){
        if(!notice)return;
        checking=true;
        const list=notice.querySelector('[data-draft-notice-errors]');
        const text=notice.querySelector('[data-draft-notice-text]');
        const unique=[...new Set(messages)];
        notice.dataset.state=unique.length?'error':'success';
        text.textContent=unique.length?'В черновике обнаружены ошибки или необходимые данные не заполнены:':'Черновик заполнен корректно, можно публиковать.';
        list.replaceChildren(...unique.map(message=>{const li=document.createElement('li');li.textContent=message;return li;}));
        list.hidden=!unique.length;
    }
    function displayServerErrors(errors={},sourcePanel=null,focus=true){
        let first=null;
        const mapped=new Set();
        for(const panel of (sourcePanel?[sourcePanel]:panels)){
            for(const field of controls(panel)){
                const date=panel.querySelector('[data-draft-date]'),time=panel.querySelector('[data-draft-time]');
                if(field===date&&date?.value&&time&&!time.value&&errors.starts_at)continue;
                const key=field===time&&date?.value&&!time.value?'starts_at':errorKey(field).replace(/\[\]$/,'');
                const entry=key&&Object.entries(errors).find(([name])=>name===key||name.startsWith(key+'.'));
                if(!entry)continue;
                const [name,messages]=entry;
                mapped.add(name);
                showError(field,Array.isArray(messages)?messages[0]:messages);saved(panel,false);
                panel.open=true;first??={panel,field};
            }
            syncError(panel);
        }
        const allMessages=Object.values(errors).flat().filter(value=>typeof value==='string');
        const unmapped=Object.entries(errors).filter(([name])=>!mapped.has(name)).flatMap(([,messages])=>messages).filter(value=>typeof value==='string');
        if(!sourcePanel)updateNotice(allMessages);
        if(sourcePanel){
            saved(sourcePanel,false);
            requestError(sourcePanel,[...new Set(unmapped.length?unmapped:allMessages)].join(' ')||'Проверьте форму и повторите попытку.',!first);
        }else if(unmapped.length)globalMessage([...new Set(unmapped)].join(' '));
        else if(!first)globalMessage('Проверьте форму и повторите попытку.');
        if(first&&focus)reveal(first.panel,first.field);
        return Boolean(first);
    }
    function scheduleCheck(immediate=false){
        if(!checking||!check)return;
        const current=++revision;
        clearTimeout(checkTimer);
        checkTimer=setTimeout(async()=>{
            if(busy){scheduleCheck();return;}
            try{
                const result=await check(panels);
                if(current!==revision)return;
                for(const panel of panels){for(const field of controls(panel))clearError(field);syncError(panel);}
                globalMessage();
                if(Object.keys(result?.errors||{}).length)displayServerErrors(result.errors,null,immediate);
                else updateNotice();
            }catch(error){if(current===revision)updateNotice([failureMessage(error,'Не удалось проверить черновик. Повторите попытку.')]);}
        },immediate?0:450);
    }
    function setBusy(value){
        busy=value;
        root.setAttribute('aria-busy',String(value));
        for(const button of root.querySelectorAll('[data-draft-apply],[data-draft-publish],[data-draft-save-all]'))button.disabled=value;
        for(const panel of panels)panel.querySelector('.event-draft-panel__body').inert=value;
    }
    for(const [index,panel] of panels.entries()){
        const dirty=event=>{
            const field=event.target;
            if(!field.matches?.('input,select,textarea'))return;
            clearError(field);
            for(const visible of controls(panel))if(errorKey(visible)===field.name)clearError(visible);
            syncError(panel);saved(panel,false);requestError(panel);scheduleCheck();
            if(panel.dataset.draftPanel==='schedule'){const rental=panels.find(p=>p.dataset.draftPanel==='rental');if(rental)saved(rental,false);}
            if(field.name==='max_participants'){const pricing=panels.find(p=>p.dataset.draftPanel==='pricing');if(pricing&&root.querySelector('[name=is_paid]')?.value==='1'&&root.querySelector('[name=participant_cost_auto]')?.value==='1')saved(pricing,false);}
        };
        panel.addEventListener('input',dirty);panel.addEventListener('change',dirty);
        panel.querySelector('[data-draft-apply]').addEventListener('click',async()=>{
            if(busy)return;
            requestError(panel);
            const invalid=validate(panel);
            if(invalid){saved(panel,false);requestError(panel,document.getElementById(invalid.dataset.draftErrorId)?.textContent||'Проверьте выделенное поле.',false);reveal(panel,invalid);return;}
            try{
                const pending=saveSection(panel);
                setBusy(true);
                const result=await pending;
                if(result?.errors){setBusy(false);displayServerErrors(result.errors,panel);return;}
                for(const key of (result?.invalidated||[])){const other=panels.find(p=>p.dataset.draftPanel===key);if(other)saved(other,false);}
                if(result?.summary!==undefined)panel.querySelector('[data-draft-summary]').textContent=result.summary;
                saved(panel,true);panel.open=false;scheduleCheck();
                const next=panels.slice(index+1).find(candidate=>candidate.querySelector('[data-draft-saved]').hidden);
                if(next)reveal(next);else requestAnimationFrame(()=>{publishButton.focus({preventScroll:true});footer.scrollIntoView(scrollOptions());});
            }catch(error){setBusy(false);saved(panel,false);requestError(panel,failureMessage(error,'Не удалось сохранить данные. Проверьте соединение и повторите попытку.'));}
            finally{setBusy(false);}
        });
    }
    publishButton.addEventListener('click',async()=>{
        if(busy)return;globalMessage();
        let first=null;
        for(const panel of panels){const field=validate(panel,true);if(field){saved(panel,false);panel.open=true;first??={panel,field};}}
        if(first){
            const messages=panels.flatMap(panel=>controls(panel).filter(field=>field.dataset.draftErrorId).map(field=>document.getElementById(field.dataset.draftErrorId)?.textContent||'Заполните обязательные поля.'));
            updateNotice(messages);reveal(first.panel,first.field);return;
        }
        try{const pending=publish(panels);setBusy(true);const result=await pending;if(result?.errors){setBusy(false);displayServerErrors(result.errors);}}
        catch(error){globalMessage(failureMessage(error,'Не удалось опубликовать мероприятие. Проверьте соединение и повторите попытку.'));}
        finally{setBusy(false);}
    });
    if(saveDraftButton&&saveDraft)saveDraftButton.addEventListener('click',async()=>{
        if(busy)return;globalMessage();
        let first=null;
        for(const panel of panels){const field=validate(panel);if(field){panel.open=true;first??={panel,field};}}
        if(first){reveal(first.panel,first.field);return;}
        try{const pending=saveDraft(panels);setBusy(true);const result=await pending;if(result?.errors){setBusy(false);displayServerErrors(result.errors);}}
        catch(error){globalMessage(failureMessage(error,'Не удалось сохранить черновик. Повторите попытку.'));}
        finally{setBusy(false);}
    });
    if(initialCheck){checking=true;scheduleCheck(true);}

}
