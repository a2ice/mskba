import { createApp, h, shallowReactive } from 'vue';
import ScheduleStudio from './ScheduleStudio.vue';
import { loadPublicDays } from './public-projection.js';
import { scheduleDates } from './calendar.js';

const clock = minute => String(Math.floor(minute/60)).padStart(2,'0')+':'+String(minute%60).padStart(2,'0');
const mounts = new Map();

function bindOverview(root) {
    if (mounts.has(root)) return;
    const button = root.querySelector('[data-schedule-overview-toggle]');
    const host = root.querySelector('[data-schedule-overview-host]');
    const fallback = root.parentElement.querySelector('[data-venue-refresh-days]');
    const dialog = document.querySelector('[data-venue-day-dialog]:not([data-event-rental-price-preview])');
    if (!button || !host || !fallback || !dialog) return;
    const range = {from:root.dataset.from,to:root.dataset.to};
    try { scheduleDates(range,9); } catch { return; }
    const state = shallowReactive({days:new Map(),errors:new Map(),loading:false,step:30,timeRange:{from:'07:00',to:'24:00'}});
    let controller=null,app=null,expanded=false;
    function openSlot(slot,intent) {
        if(!expanded || state.loading)return;
        dialog.dispatchEvent(new CustomEvent('mskba:choose-court',{
            detail:{courtId:Number(root.dataset.courtId),date:slot.date,startsAt:clock(slot.start),intent,bookingKey:slot.groupKey?.slice(slot.date.length+1)||null},
        }));
    }
    function close(){
        expanded=false;controller?.abort();controller=null;
        if(app){app.unmount();app=null;}
        host.hidden=true;fallback.hidden=false;
        button.textContent='Расписание и цены';button.setAttribute('aria-expanded','false');
    }
    async function load(){
        controller?.abort();
        const active=new AbortController();controller=active;state.loading=true;
        state.days=new Map();state.errors=new Map();
        try{
            const result=await loadPublicDays({dayUrl:root.dataset.dayUrl,courtId:root.dataset.courtId,dateRange:range,signal:active.signal});
            if(active.signal.aborted||!expanded||!root.isConnected)return;
            const days=[...result.days.values()];
            const step=days[0]?.step||30;
            const compatible=days.filter(day=>day.step===step);
            const errors=new Map(result.errors);
            for(const day of days)if(day.step!==step)errors.set(day.date,'Шаг расписания изменился');
            const slots=compatible.flatMap(day=>[...day.slots.values()]);
            state.step=step;state.days=new Map(compatible.map(day=>[day.date,day]));state.errors=errors;
            if(slots.length)state.timeRange={from:clock(Math.min(...slots.map(s=>s.start))),to:clock(Math.max(...slots.map(s=>s.end)))};
        }catch(error){
            if(active.signal.aborted||!expanded)return;
            state.errors=new Map(scheduleDates(range,9).map(date=>[date,'Не удалось загрузить расписание']));
        }finally{if(!active.signal.aborted&&expanded)state.loading=false;}
    }
    function toggle(){
        if(expanded){close();return;}
        expanded=true;host.hidden=false;fallback.hidden=true;
        button.textContent='Свернуть расписание';button.setAttribute('aria-expanded','true');
        state.loading=true;
        try{
            app=createApp({setup(){return ()=>h(ScheduleStudio,{
                dateRange:range,timeRange:state.timeRange,days:state.days,errors:state.errors,step:state.step,
                loading:state.loading,layout:'embedded',showHeader:false,openOccupied:true,openInquiry:true,
                onSelectSlot:slot=>openSlot(slot,slot.inquiryAllowed&&!slot.selectable?'inquiry':'select'),onOpenEvent:slot=>openSlot(slot,'occupied'),onRetry:load,
            });}});
            app.config.errorHandler=()=>queueMicrotask(close);
            app.mount(host);void load();
        }catch{close();}
    }
    button.addEventListener('click',toggle);
    mounts.set(root,{dispose(){close();button.removeEventListener('click',toggle);}});
}
function refresh(){
    for(const [root,mount] of mounts)if(!root.isConnected){mount.dispose();mounts.delete(root);}
    document.querySelectorAll('[data-schedule-studio-overview]').forEach(bindOverview);
}
export function initPublicScheduleOverview(){
    refresh();
    document.addEventListener('mskba:venue-schedule-replaced',refresh);
    window.addEventListener('pageshow', event=>{if(event.persisted)refresh();});
    window.addEventListener('pagehide',()=>{for(const mount of mounts.values())mount.dispose();mounts.clear();});
}
