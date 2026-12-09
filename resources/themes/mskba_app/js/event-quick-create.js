import {mountDraftStartFields} from '../../../js/event-draft-panels.js';
// Compact draft creation; the existing contact/auth gate and canonical venue
// selector are shared with the rest of the portal.
(() => {
    const dialog=document.querySelector('[data-quick-event-dialog]');
    const authNotice=document.querySelector('[data-quick-auth-info]');
    if(!dialog||!authNotice||typeof dialog.showModal!=='function')return;
    const form=dialog.querySelector('[data-quick-event-form]');
    const submit=dialog.querySelector('[data-quick-submit]');
    const back=dialog.querySelector('[data-quick-event-back]');
    let playOrigin=null;
    const type=form.elements.namedItem('type'), title=form.querySelector('[data-quick-title]');
    const venue=form.querySelector('[data-quick-venue]'), venueSearch=form.querySelector('[data-quick-venue-search]');
    const court=form.querySelector('[data-quick-court]'), starts=form.querySelector('[data-quick-starts-at]');
    const feedback=form.querySelector('[data-quick-feedback]');
    mountDraftStartFields(form);
    const date=form.querySelector('[data-draft-date]'),time=form.querySelector('[data-draft-time]');
    const courts=JSON.parse(dialog.dataset.courts||'{}'), venueMeta=JSON.parse(dialog.dataset.venueMeta||'{}');
    const storageKey='mskba:event-quick-create:'+location.pathname;
    let authenticated=dialog.dataset.authenticated==='1',editingTitle=false,saving=false;
    const csrf=()=>document.querySelector('meta[name="csrf-token"]')?.content||'';
    const report=text=>{feedback.textContent=text;feedback.hidden=!text;};
    function clearValidation(field){
        field.removeAttribute('aria-invalid');
        report('');
        field.closest('.quick-event-dialog__field')?.querySelector('.quick-event-dialog__error')?.remove();
    }
    function markError(field,message){
        clearValidation(field);field.setAttribute('aria-invalid','true');
        const box=field.closest('.quick-event-dialog__field');
        if(box){const text=document.createElement('small');text.className='quick-event-dialog__error';text.textContent=message||'Проверьте введённое значение.';box.append(text);}
        field.focus();
    }
    function validateForm(){
        for(const field of [title,type,venueSearch,date,time]){
            clearValidation(field);
            if(!field.checkValidity()||(field===venueSearch&&field.value.trim()&&!venue.value)){
                markError(field,field.validationMessage||'Выберите площадку из списка.');return false;
            }
        }
        return true;
    }
    function updateAutoTitle(){
        if(editingTitle)return;
        const place=venueMeta[venue.value];
        const metro=String(place?.primary_metro||place?.metro_stations?.[0]||'').trim();
        const street=String(place?.street||'').trim();
        const location=metro?' на м. '+metro:street?' на '+(/^(?:ул\.|улица\b)/iu.test(street)?street:'ул. '+street):venue.value?' на площадке':'';
        title.value=(type.selectedOptions[0]?.textContent?.trim()||'Игра')+location;
    }
    function syncCourt(){
        const choices=courts[venue.value]||[];
        if(choices.length===1)court.value=String(choices[0].id);
        else if(!choices.some(item=>String(item.id)===court.value))court.value='';
    }
    type.addEventListener('change',updateAutoTitle);
    title.addEventListener('input',()=>{editingTitle=true;});
    venue.addEventListener('change',event=>{
        if(event.detail?.venue)venueMeta[venue.value]=event.detail.venue;
        clearValidation(venueSearch);syncCourt();updateAutoTitle();
    });
    for(const field of [title,type,venueSearch,date,time]){
        field.addEventListener('input',()=>clearValidation(field));
        field.addEventListener('change',()=>clearValidation(field));
    }
    syncCourt();updateAutoTitle();
    function values(){
        return {event_request_id:form.elements.namedItem('event_request_id').value,
            title:title.value.trim(),type:type.value,venue_id:venue.value||null,
            venue_court_id:court.value||null,starts_at:starts.value||null};
    }
    const save=(awaitingContact=false,contactSatisfied=false)=>{try{
        sessionStorage.setItem(storageKey,JSON.stringify({version:2,draft:values(),at:Date.now(),awaitingContact,contactSatisfied,playOrigin,pendingContact:awaitingContact?pendingContact:null}));
    }catch{}};
    const clear=()=>{try{sessionStorage.removeItem(storageKey);
        if(sessionStorage.getItem('mskba:auth:pending-flow')==='quick-event')sessionStorage.removeItem('mskba:auth:pending-flow');
    }catch{}};
    function restore(saved){
        const data=saved?.draft;if(!data)return false;
        playOrigin=['choice','list'].includes(saved.playOrigin)?saved.playOrigin:null;
        if(back)back.hidden=!playOrigin;
        if(data.event_request_id)form.elements.namedItem('event_request_id').value=data.event_request_id;
        if(data.type&&[...type.options].some(o=>o.value===data.type))type.value=data.type;
        editingTitle=Boolean(data.title);
        if(data.title)title.value=data.title;
        venue.value=String(data.venue_id||'');court.value=String(data.venue_court_id||'');
        venue.dispatchEvent(new Event('change',{bubbles:true}));
        starts.value=data.starts_at||data.slots?.[0]?.starts_at||'';
        starts.dispatchEvent(new Event('input',{bubbles:true}));
        return true;
    }
    let pendingContact=null;
    const contactButton=document.createElement('button');
    contactButton.type='button';
    contactButton.className=submit.className;
    contactButton.hidden=true;
    feedback.after(contactButton);
    function requireContact(result){
        pendingContact=result.pending_contact||null;
        report(result.message);
        contactButton.textContent=pendingContact?'Продолжить подтверждение':'Подтвердить контакт';
        contactButton.hidden=false;
        save(true);
    }
    contactButton.addEventListener('click',()=>{
        save(true);
        if(pendingContact===undefined)pendingContact=null;
        const modal=document.querySelector('[data-contact-add-modal]');
        if(!modal){
            if(dialog.classList.contains('quick-event-dialog--app'))location.reload();
            else location.assign('/account/contacts');
            return;
        }
        modal.addEventListener('close',()=>{
            if(!dialog.open)dialog.showModal();
            if(modal.dataset.contactVerified==='true'){
                pendingContact=null;
                contactButton.hidden=true;
                report('');
                // Preserve the draft without automatically creating the event.
                save(true,true);
            } else {
                report('Для сохранения мероприятия необходимо подтвердить контакт.');
            }
        },{once:true});
        dialog.close();
        window.dispatchEvent(new CustomEvent('mskba:contact:add',{detail:{resume:pendingContact,requireVerified:true}}));
    });
    window.addEventListener('mskba:contact:pending',event=>{
        if(event.detail?.id&&!contactButton.hidden){pendingContact=event.detail;contactButton.textContent='Продолжить подтверждение';save(true);}
    });
    async function submitCreation(){
        if(saving)return;
        saving=true;submit.disabled=true;const originalLabel=submit.textContent;submit.textContent='Сохраняем мероприятие…';report('');
        try{
            const response=await fetch(form.action,{method:'POST',credentials:'same-origin',headers:{
                'Accept':'application/json','Content-Type':'application/json',
                'X-Requested-With':'XMLHttpRequest','X-CSRF-TOKEN':csrf(),
            },body:JSON.stringify(values())});
            const result=await response.json().catch(()=>({}));
            if(result.code==='CONTACT_REQUIRED'){requireContact(result);return;}
            contactButton.hidden=true;
            if(!response.ok){
                const errors=result.errors||{};
                const key=Object.keys(errors)[0];
                const field=key==='venue_id'?venueSearch:key==='starts_at'?date:form.elements.namedItem(key);
                if(field&&field.type!=='hidden'){markError(field,errors[key]?.[0]);return;}
                throw Error(response.status>=500?'Не удалось создать мероприятие. Повторите попытку.':Object.values(result.errors||{}).flat()[0]||result.message||'Не удалось создать мероприятие.');
            }
            if(!result.event_url)throw Error('Сервер не вернул ссылку на мероприятие.');
            clear();
            window.location.assign(result.event_url);
        }catch(e){report(e.message);}
        finally{saving=false;submit.disabled=false;submit.textContent=originalLabel;}
    }
    form.addEventListener('submit',event=>{
        event.preventDefault();
        if(!validateForm())return;
        if(!authenticated){
            save();dialog.close();authNotice.showModal();return;
        }
        void submitCreation();
    });
    document.addEventListener('click',event=>{
        const trigger=event.target.closest?.('[data-quick-event-open]');
        if(!trigger)return;
        event.preventDefault();
        playOrigin=['choice','list'].includes(trigger.dataset.venuePlayOrigin)?trigger.dataset.venuePlayOrigin:null;
        if(back)back.hidden=!playOrigin;
        const fromVenue=trigger.dataset.quickEventVenueId;
        if(fromVenue){
            venue.value=fromVenue;
            venue.dispatchEvent(new Event('change',{bubbles:true}));
            const fromCourt=trigger.dataset.quickEventCourtId||dialog.dataset.initialCourtId;
            if(fromCourt && (courts[venue.value]||[]).some(option=>String(option.id)===fromCourt))court.value=fromCourt;
        }
        document.querySelector('[data-venue-play-dialog][open]')?.close();
        document.querySelector('[data-venue-choice-dialog][open]')?.close();
        if(!dialog.open)dialog.showModal();
        updateAutoTitle();title.focus();
    });
    back?.addEventListener('click',()=>{
        if(!playOrigin||saving)return;
        dialog.close();
        document.querySelector('[data-venue-play-dialog]')?.dispatchEvent(new CustomEvent('mskba:venue-play-return',{detail:{step:playOrigin}}));
    });
    dialog.querySelectorAll('[data-quick-event-close]').forEach(button=>
        button.addEventListener('click',()=>dialog.close()));
    authNotice.querySelectorAll('[data-quick-auth-close]').forEach(button=>
        button.addEventListener('click',()=>authNotice.close()));
    authNotice.querySelector('[data-quick-auth-login]').addEventListener('click',()=>{
        authNotice.close();
        try{sessionStorage.setItem('mskba:auth:pending-flow','quick-event');}catch{}
        window.dispatchEvent(new CustomEvent('mskba:auth:open',{detail:{mode:'login',stayOnPage:true}}));
        // The legacy theme uses the established classic auth modal.
        const legacy=document.querySelector('[data-venue-booking-auth], [data-modal-target="auth-entry-classic"]');
        if(legacy&&!document.querySelector('[data-app-auth-root]'))legacy.click();
    });
    function resume(){
        let value=null;
        try{value=JSON.parse(sessionStorage.getItem(storageKey)||'null');}catch{}
        if(!value||(!value.awaitingContact&&Date.now()-value.at>20*60*1000)){clear();return;}
        if(!restore(value))return;
        if(!dialog.open)dialog.showModal();
        if(value.awaitingContact){
            if(value.contactSatisfied){
                pendingContact=null;contactButton.hidden=true;report('');return;
            }
            report('Подтвердите контакт или повторите сохранение мероприятия.');
            pendingContact=value.pendingContact||null;
            contactButton.textContent='Продолжить подтверждение';
            contactButton.hidden=false;
            return;
        }
        if(value.version!==2){report('Форма создания обновилась. Проверьте данные и создайте черновик.');return;}
        if(validateForm())void submitCreation();
    }
    window.addEventListener('mskba:auth:success',()=>{
        authenticated=true;dialog.dataset.authenticated='1';resume();
    });
    if(authenticated)queueMicrotask(resume);
    for(const modal of [dialog,authNotice]){
        let pointerOutside=false;
        modal.addEventListener('pointerdown',event=>{pointerOutside=event.target===modal;});
        modal.addEventListener('pointerup',event=>{if(pointerOutside&&event.target===modal)modal.close();pointerOutside=false;});
        modal.addEventListener('pointercancel',()=>{pointerOutside=false;});
    }
})();
