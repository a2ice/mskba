import {mountEventDraftPanels} from '../../../js/event-draft-panels.js';

for(const root of document.querySelectorAll('[data-event-draft-venue-root]')){
    const field=name=>root.elements.namedItem(name);
    const venue=field('venue_id'), court=field('venue_court_id'), starts=field('starts_at'), duration=field('duration_minutes');
    const courts=JSON.parse(root.dataset.courts||'{}');
    const courtField=root.querySelector('[data-draft-court-field]');
    const priceLink=root.querySelector('[data-event-rent-price-open]');
    const scheduleLink=root.querySelector('[data-draft-schedule-preview]');
    const scheduleResult=root.querySelector('[data-draft-schedule-preview-result]');
    const previewButtons=[priceLink,scheduleLink].filter(Boolean);
    const rentEnabled=field('cost_inclusion_rent'), rentPrice=field('cost_inclusion_rent_price');
    const priceVenues=new Set((JSON.parse(root.dataset.priceVenues||'[]')).map(String));
    let preview=null, pending=null;
    const hasBooking=root.dataset.hasBooking==='1';
    function syncEstimate(){if(scheduleResult)scheduleResult.hidden=true;syncRental();}
    const signalChange=control=>control.dispatchEvent(new Event('input',{bubbles:true}));
    function syncCourt(selected=court.value){
        const options=courts[venue.value]||[];
        court.replaceChildren(new Option('Любой зал',''),...options.map(item=>new Option(item.name,String(item.id))));
        court.value=options.length===1?String(options[0].id):options.some(item=>String(item.id)===selected)?selected:'';
        courtField.hidden=!venue.value;court.disabled=!venue.value;
    }
    function syncRental(){
        const canPreview=priceVenues.has(venue.value);
        if(scheduleLink)scheduleLink.hidden=!canPreview;
        if(priceLink)priceLink.hidden=!(canPreview&&rentEnabled.value==='1'&&field('is_paid').value==='1');
    }
    syncCourt(court.dataset.selected||'');syncRental();
    const capacity=field('max_participants'),organizer=root.querySelector('[data-draft-organizer-toggle]'),fallback=root.querySelector('[data-draft-organizer-fallback]');
    function syncOrganizer(){
        if(!organizer||!fallback)return;
        const checkbox=organizer.querySelector('input'),visible=Number(capacity.value)>0;
        organizer.hidden=!visible;checkbox.disabled=!visible;
        fallback.value=visible?'0':(checkbox.checked?'1':'0');
    }
    capacity?.addEventListener('input',syncOrganizer);syncOrganizer();
    venue.addEventListener('change',()=>{pending?.abort();preview?.querySelectorAll('dialog[open]').forEach(node=>node.close());preview?.remove();preview=null;syncCourt();syncEstimate();});
    root.addEventListener('change',syncRental);
    for(const control of [court,starts,duration])control.addEventListener('input',syncEstimate);
    function values(panel){
        const data={};
        const controls=[...panel.querySelectorAll('input[name],select[name],textarea[name]')];
        for(const control of controls){
            if(control.matches(':disabled')||((control.type==='checkbox'||control.type==='radio')&&!control.checked))continue;
            const key=control.name;
            if(key.endsWith('[]'))(data[key.slice(0,-2)]??=[]).push(control.value);
            else data[key]=control.value===''?null:control.value;
        }
        return data;
    }
    async function request(url,method,data){
        const response=await fetch(url,{method,credentials:'same-origin',headers:{
            Accept:'application/json','Content-Type':'application/json','X-Requested-With':'XMLHttpRequest','X-CSRF-TOKEN':field('_token').value,
        },body:JSON.stringify(data)});
        const payload=await response.json().catch(()=>null);
        if(response.status===422&&payload?.errors)return {errors:payload.errors};
        // Do not leak raw server exceptions / SQL to the organizer.
        const messages={401:'Войдите в аккаунт и повторите попытку.',403:'Нет доступа к изменению мероприятия.',404:'Черновик не найден. Обновите страницу.',405:'Метод сохранения недоступен. Обновите страницу.',409:'Состояние черновика изменилось. Обновите страницу.',419:'Сессия истекла. Обновите страницу и повторите попытку.',429:'Слишком много запросов. Повторите попытку позже.'};
        if(!response.ok||!payload||response.redirected){
            const status=response.status;
            const error=new Error(response.redirected?'Сессия изменилась. Обновите страницу.':messages[status]||(status>=500?'Ошибка сервера (HTTP '+status+'). Повторите попытку.':'Не удалось обработать ответ сервера (HTTP '+status+').'));
            error.userFacing=true;
            throw error;
        }
        return payload;
    }
    const creating=root.dataset.creating==='1';
    const sections=panels=>Object.fromEntries(panels.map(panel=>[panel.dataset.draftPanel,values(panel)]));
    async function create(panels,publish){
        const all=sections(panels);
        const payload=await request(root.dataset.createUrl,'POST',{event_request_id:field('event_request_id').value,title:all.base.title,type:all.base.type,sections:all,publish});
        if(payload.event_url)location.assign(payload.event_url);
        return payload;
    }
    root.addEventListener('submit',event=>event.preventDefault());
    mountEventDraftPanels(root,{
        initialCheck:root.dataset.checkOnLoad==='1',
        check:creating?null:panels=>request(root.dataset.checkUrl,'POST',{sections:sections(panels)}),
        saveDraft:creating?panels=>create(panels,false):null,
        async saveSection(panel){
            if(creating){
                if(panel.dataset.draftPanel==='participants')root.dispatchEvent(new CustomEvent('mskba:event-capacity-applied',{detail:{capacity:values(panel).max_participants}}));
                return {summary:'Заполнено · не сохранено на сервере'};
            }
            const response=await request(root.dataset.saveUrl.replace('__SECTION__',panel.dataset.draftPanel),'PATCH',values(panel));
            if(!response.errors){
                if(typeof response.summary!=='string'||!Number.isFinite(Number(response.version))){
                    const error=new Error('Сервер вернул неполный ответ. Обновите страницу и проверьте данные.');
                    error.userFacing=true;throw error;
                }
                if(panel.dataset.draftPanel==='participants')root.dispatchEvent(new CustomEvent('mskba:event-capacity-applied',{detail:{capacity:values(panel).max_participants}}));
            }
            return response;
        },
        async publish(panels){
            if(creating)return create(panels,true);
            const payload=await request(root.dataset.publishUrl,'POST',{sections:sections(panels)});
            if(payload.event_url)location.assign(payload.event_url);
            return payload;
        },
    });
    async function openPrices(event){
        if(!priceVenues.has(venue.value)||pending)return;
        const trigger=event.currentTarget;
        const previewError=trigger===scheduleLink ? root.querySelector('[data-draft-schedule-preview-error]')
            : root.querySelector('[data-event-rent-price-error]');
        preview?.remove();preview=null;
        const id=venue.value,controller=new AbortController();pending=controller;
        previewButtons.forEach(button=>button.disabled=true);
        for(const node of [root.querySelector('[data-draft-schedule-preview-error]'),root.querySelector('[data-event-rent-price-error]')])if(node)node.hidden=true;
        try{
            const url=new URL(root.dataset.pricePreviewUrl.replace('__VENUE__',encodeURIComponent(id)),location.origin);
            url.searchParams.set('event_rental_preview','1');
            const [day,search,response]=await Promise.all([import('./venue-detail.js'),import('./venue-rental-search.js'),
                fetch(url,{headers:{Accept:'text/html'},credentials:'same-origin',cache:'no-store',signal:controller.signal})]);
            if(!response.ok)throw Error('Для этой площадки просмотр стоимости аренды недоступен.');
            const html=await response.text();
            if(controller.signal.aborted||venue.value!==id)return;
            const template=document.createElement('template');template.innerHTML=html;
            const searchDialog=template.content.querySelector('[data-rental-search-dialog][data-event-rental-price-preview]');
            const dayDialog=template.content.querySelector('[data-venue-day-dialog][data-event-rental-price-preview]');
            if(!searchDialog||!dayDialog||template.content.querySelector('script'))throw Error('Не удалось открыть расписание.');
            preview=document.createElement('div');preview.append(searchDialog,dayDialog);document.body.append(preview);
            day.mountVenueDayBooking(dayDialog,{previewOnly:true});
            const picker=search.mountVenueRentalSearch(searchDialog,dayDialog,{allowApply:!hasBooking,onApplyPrice(minor,selection){
                if(hasBooking||venue.value!==id||!Number.isSafeInteger(minor)||minor<0||!selection)return;
                court.value=String(selection.venue_court_id);starts.value=selection.starts_at;
                if(![...duration.options].some(o=>o.value===String(selection.duration_minutes)))duration.add(new Option(selection.duration_minutes+' мин.',String(selection.duration_minutes)));
                duration.value=String(selection.duration_minutes);
                [court,starts,duration].forEach(signalChange);
                if(rentPrice){rentPrice.value=(minor/100).toFixed(2);signalChange(rentPrice);}
                if(scheduleResult){scheduleResult.textContent='Выбрано: '+selection.starts_at.replace('T',' ')+' · '+selection.duration_minutes+' мин. · '+(minor/100).toLocaleString('ru-RU')+' руб.'+' · Нажмите «Применить», чтобы сохранить время.';scheduleResult.hidden=false;}
                root.querySelector('[data-draft-panel="schedule"]').open=true;
            }});
            const prefill={date:root.querySelector('[data-draft-date]')?.value||starts.value.slice(0,10),time:root.querySelector('[data-draft-time]')?.value||starts.value.slice(11,16),courtId:court.value};
            if(prefill.date)picker.openDate(prefill);else picker.open(true,prefill);
        }catch(e){if(!controller.signal.aborted&&previewError){previewError.textContent=e.message;previewError.hidden=false;}}
        finally{if(pending===controller){pending=null;previewButtons.forEach(button=>button.disabled=false);}}
    }
    previewButtons.forEach(button=>button.addEventListener('click',openPrices));
}
