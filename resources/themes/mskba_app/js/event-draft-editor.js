import {mountEventDraftPanels} from '../../../js/event-draft-panels.js';

for(const root of document.querySelectorAll('[data-event-draft-venue-root]')){
    const field=name=>root.elements.namedItem(name);
    const venue=field('venue_id'), court=field('venue_court_id'), starts=field('starts_at'), duration=field('duration_minutes');
    const courts=JSON.parse(root.dataset.courts||'{}');
    const courtField=root.querySelector('[data-draft-court-field]');
    const rentalButton=root.querySelector('[data-draft-rental-preview]');
    const priceLink=root.querySelector('[data-event-rent-price-open]');
    const rentEnabled=field('cost_inclusion_rent'), rentPrice=field('cost_inclusion_rent_price');
    const result=root.querySelector('[data-draft-rental-result]'), error=root.querySelector('[data-draft-rental-error]');
    let preview=null, pending=null;
    const signalChange=control=>control.dispatchEvent(new Event('input',{bubbles:true}));
    function syncCourt(selected=court.value){
        const options=courts[venue.value]||[];
        court.replaceChildren(new Option('Любой зал',''),...options.map(item=>new Option(item.name,String(item.id))));
        court.value=options.length===1?String(options[0].id):options.some(item=>String(item.id)===selected)?selected:'';
        courtField.hidden=!venue.value;court.disabled=!venue.value;
    }
    function syncRental(){
        rentalButton.hidden=!venue.value;
        if(priceLink)priceLink.hidden=!(venue.value&&rentEnabled.value==='1'&&field('is_paid').value==='1');
    }
    syncCourt(court.dataset.selected||'');syncRental();
    venue.addEventListener('change',()=>{pending?.abort();preview?.querySelectorAll('dialog[open]').forEach(node=>node.close());preview?.remove();preview=null;syncCourt();syncRental();result.hidden=true;});
    root.addEventListener('change',syncRental);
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
        const payload=await response.json().catch(()=>({}));
        if(response.status===422&&payload.errors)return {errors:payload.errors};
        if(!response.ok)throw Error(payload.message||'Не удалось сохранить данные.');
        return payload;
    }
    root.addEventListener('submit',event=>event.preventDefault());
    mountEventDraftPanels(root,{
        saveSection(panel){return request(root.dataset.saveUrl.replace('__SECTION__',panel.dataset.draftPanel),'PATCH',values(panel));},
        async publish(panels){
            const payload=await request(root.dataset.publishUrl,'POST',{sections:Object.fromEntries(panels.map(panel=>[panel.dataset.draftPanel,values(panel)]))});
            if(payload.event_url)location.assign(payload.event_url);
            return payload;
        },
    });
    async function openPrices(){
        if(!venue.value||pending)return;
        preview?.remove();preview=null;
        const id=venue.value,controller=new AbortController();pending=controller;
        rentalButton.disabled=true;if(priceLink)priceLink.disabled=true;error.hidden=true;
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
            const picker=search.mountVenueRentalSearch(searchDialog,dayDialog,{onApplyPrice(minor,selection){
                if(venue.value!==id||!Number.isSafeInteger(minor)||minor<0||!selection)return;
                court.value=String(selection.venue_court_id);starts.value=selection.starts_at;duration.value=String(selection.duration_minutes);
                [court,starts,duration].forEach(signalChange);
                if(rentPrice){rentPrice.value=(minor/100).toFixed(2);signalChange(rentPrice);}
                result.textContent='Выбрано: '+selection.starts_at.replace('T',' ')+' · '+selection.duration_minutes+' мин. · '+(minor/100).toLocaleString('ru-RU')+' руб.';
                result.hidden=false;
                root.querySelector('[data-draft-panel="schedule"]').open=true;
                root.querySelector('[data-draft-panel="rental"] [data-draft-saved]').hidden=true;
            }});
            picker.open();
        }catch(e){if(!controller.signal.aborted){error.textContent=e.message;error.hidden=false;}}
        finally{if(pending===controller){pending=null;rentalButton.disabled=false;if(priceLink)priceLink.disabled=false;}}
    }
    rentalButton.addEventListener('click',openPrices);priceLink?.addEventListener('click',openPrices);
}
