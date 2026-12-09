import { createApp, h, ref } from 'vue';
import ScheduleStudio from './ScheduleStudio.vue';
import ExternalClaimDialog from './ExternalClaimDialog.vue';
import {toggleExternalClaim,externalClaimPayload,externalClaimKeys} from './external-claim-selection.js';
import { scheduleDates } from './calendar.js';
import { projectPublicDay } from './public-projection.js';

const root = document.querySelector('[data-schedule-studio-fixture]');
if (root) {
    const state = root.dataset.state || 'normal';
    const dateRange = {from:'2026-12-07',to:state==='compact'?'2026-12-09':'2026-12-15'};
    const dates = scheduleDates(dateRange,9);
    const days = new Map(), errors = new Map();
    const clock = value => String(Math.floor(value/60)).padStart(2,'0')+':'+String(value%60).padStart(2,'0');
    for (const date of dates) {
        if(state==='error'&&date===dates[1]){errors.set(date,'Не удалось загрузить расписание');continue;}
        const slots = Array.from({length:26},(_,i)=>{
            const start=540+i*30;
            const event=date===dates[0]&&start>=1080&&start<1200;
            const occupied=date===dates[1]&&start>=1140&&start<1260;
            const uncertain=date===dates[2];
            return {starts_at:clock(start),ends_at:clock(start+30),status:event||occupied?'booked':uncertain?'requestable':'available',selectable:!event&&!occupied,price_minor:350000,
                booking_group:event?{key:'game',event:{public:true,title:'Вечерний баскетбол',description:'Игра 5×5',confirmed_count:8,max_participants:12,participation:{can_join:true,state:'open'}}}:occupied?{key:'private',event:{public:false}}:null};
        });
        days.set(date,projectPublicDay({date,venue_court_id:1,venue_court_name:'Основной зал',step_minutes:30,minimum_minutes:60,maximum_minutes:480,booking_enabled:true,slots},date,1));
    }
    const notice=ref('');
    const claimDemo=state==='external-claim';
    const claimInfoDemo=state==='claim-info';
    const rental=state==='rental'||claimDemo||claimInfoDemo;
    const court=ref('1'),activeDate=ref(dateRange.from);
    const courtOptions=[{id:1,name:'Универсальный зал №1'},{id:2,name:'Универсальный зал №2'}];
    const refreshing=ref(false);
    const claim=ref(null),claimOpen=ref(false),ordinary=ref(null),interval=ref(null);
    const demoChannels=[{value:'venue_site',label:'Сайт площадки'},{value:'phone',label:'По телефону'},{value:'other',label:'Другой канал'}];
    // This capability is fixture-only. Product API must explicitly authorize it.
    if(claimDemo){
        for(const day of days.values())for(const cell of day.slots.values()){
            if(cell.status==='booked'&&!cell.event)cell.externalClaimAllowed=true;
        }
    }
    if(claimInfoDemo){
        for(const [date,day] of days)for(const slot of day.slots.values()){
            if(date===dates[1]&&slot.status==='booked'){
                slot.claims=[{status:'pending',label:'На рассмотрении',mine:true,url:'/demo-chat'}];
                slot.ownClaim=slot.claims[0];
            }
        }
        const dialog=root.closest('dialog');if(dialog&&!dialog.open)dialog.showModal();
    }
    function clear(){claim.value=null;ordinary.value=null;claimOpen.value=false;}
    function claimInfo(){
        if(!claim.value)return null;
        return {date:claim.value.date,time:clock(claim.value.start)+'–'+clock(claim.value.end),
            duration:claim.value.end-claim.value.start,court:courtOptions.find(item=>String(item.id)===court.value)?.name,
            status:'Занятые интервалы',externalClaim:true};
    }
    function selectClaim(slot){
        if(!claimDemo)return;
        if(ordinary.value){notice.value='Сначала снимите выделение свободного интервала.';return;}
        const day=days.get(slot.date);
        const context={...day,courtId:Number(court.value)};
        const next=toggleExternalClaim(claim.value,context,slot);
        if(next===claim.value){notice.value='Выберите непрерывные занятые интервалы одного дня.';return;}
        claim.value=next;activeDate.value=slot.date;notice.value='';
    }
    function openClaim(){
        const info=claimInfo(),data=claim.value&&externalClaimPayload({...days.get(claim.value.date),courtId:Number(court.value)},claim.value);
        if(!data||!info)return;
        interval.value={...info,venue:'Кампус на Яхромской',key:JSON.stringify(data)};
        claimOpen.value=true;
    }


    createApp({setup(){return ()=>h('div',rental?{style:'height:100%;display:flex;flex-direction:column;min-height:0'}:{},[
        h(ScheduleStudio,{dateRange,timeRange:{from:'09:00',to:'22:00'},days,errors,step:30,venueName:'Campus',courtName:rental?courtOptions.find(item=>String(item.id)===court.value)?.name:'Основной зал',layout:state==='compact'?'compact':rental?'dialog':'embedded',showHeader:state!=='compact',
            rentalToolbar:rental,courtOptions,selectedCourt:court.value,activeDate:activeDate.value,initialTime:rental?'18:00':'',
            navigation:rental?dateRange:null,loading:refreshing.value,
            allowExternalClaim:claimDemo||claimInfoDemo,onOpenClaimConversation:()=>{notice.value='Демо: переход к своей заявке (без запроса к API)';},selectionInfo:claimInfo(),selectedStarts:claim.value?externalClaimKeys(claim.value,30):ordinary.value?[ordinary.value.date+'|'+ordinary.value.start]:[],
            onSelectExternalClaim:selectClaim,onOpenExternalClaim:openClaim,onClearSelection:clear,
            onNavigate:date=>{clear();activeDate.value=date;notice.value='Демо: выбран день '+date;},
            onChangeCourt:id=>{clear();court.value=id;notice.value='Демо: выбран '+courtOptions.find(item=>String(item.id)===id)?.name;},
            onRefresh:()=>{clear();refreshing.value=true;notice.value='Демо: обновление расписания';queueMicrotask(()=>{refreshing.value=false;notice.value='Демо: расписание обновлено';});},
            onSelectSlot:slot=>{
                if(claimDemo){if(claim.value){notice.value='Сначала снимите выделение занятых интервалов.';return;}ordinary.value=ordinary.value?.date===slot.date&&ordinary.value?.start===slot.start?null:slot;}
                notice.value='Демо: выбран '+slot.date+' '+clock(slot.start);
            },
            onOpenEvent:slot=>{notice.value='Демо: '+(slot.event?.title||'Сведения о занятости');},
            onRetry:()=>{notice.value='Демо: повторная загрузка';}}),
        ...(claimDemo?[
            h('div',{style:'display:flex;justify-content:flex-end;gap:8px;padding:8px'},[
                h('button',{class:'button secondary',type:'button',onClick:clear},'Снять выделение'),
                h('button',{class:'button primary',type:'button',disabled:!ordinary.value||!!claim.value},'Забронировать'),
            ]),
            h(ExternalClaimDialog,{open:claimOpen.value,interval:interval.value,channels:demoChannels,
                onBack:()=>{claimOpen.value=false;},
                onSubmit:form=>{claimOpen.value=false;clear();notice.value='Демо: заявка на модерацию подготовлена. Данные не отправлялись.';}}),
        ]:[]),
        h('p',{class:'muted',role:'status'},notice.value),
    ])}}).mount(root);
}
