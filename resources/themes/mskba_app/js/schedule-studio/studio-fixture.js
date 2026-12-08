import { createApp, h, ref } from 'vue';
import ScheduleStudio from './ScheduleStudio.vue';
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
    createApp({setup(){return ()=>h('div',[
        h(ScheduleStudio,{dateRange,timeRange:{from:'09:00',to:'22:00'},days,errors,step:30,venueName:'Campus',courtName:'Основной зал',layout:state==='compact'?'compact':'embedded',showHeader:state!=='compact',
            onSelectSlot:slot=>{notice.value='Демо: выбран '+slot.date+' '+clock(slot.start);},
            onOpenEvent:slot=>{notice.value='Демо: '+slot.event.title;},
            onRetry:()=>{notice.value='Демо: повторная загрузка';}}),
        h('p',{class:'muted',role:'status'},notice.value),
    ])}}).mount(root);
}
