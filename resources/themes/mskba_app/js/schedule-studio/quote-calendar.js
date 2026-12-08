import {createApp,h,shallowReactive} from 'vue';
import ScheduleStudio from './ScheduleStudio.vue';
import {loadPublicDays} from './public-projection.js';
import {calendarBounds,isScheduleDate} from './calendar.js';
import {toggleQuoteSlot,quoteSelection,fixedQuoteRange} from './quote-selection.js';

const validScope=value=>['whole','half_a','half_b'].includes(value);
const clock=minute=>String(Math.floor(minute/60)).padStart(2,'0')+':'+String(minute%60).padStart(2,'0');

export function mountQuoteCalendar(root,{court,start,duration,scope,onApply,onUnavailable,allowInquiry=true,fixedDuration=null}){
    const host=root.querySelector('[data-quote-calendar-host]');
    const date=root.querySelector('[data-quote-calendar-date]');
    const apply=root.querySelector('[data-quote-calendar-apply]');
    const status=root.querySelector('[data-quote-calendar-status]');
    const retry=root.querySelector('[data-quote-calendar-retry]');
    if(!host||!date||!apply||!status||!retry||!root.dataset.timezone)return null;
    const bounds=()=>calendarBounds(root.dataset.from,court.selectedOptions[0]?.dataset.calendarMaxDate||root.dataset.to);
    const allowed=value=>{try{const {from,to}=bounds();return isScheduleDate(value)&&value>=from&&value<=to;}catch{return false;}};
    try{bounds();}catch{return null;}
    const state=shallowReactive({dateRange:{from:root.dataset.from,to:root.dataset.from},days:new Map(),errors:new Map(),loading:false,step:30,timeRange:{from:'07:00',to:'24:00'},selected:[]});
    let app=null,controller=null,expanded=false,failed=false,loadedCourt='',loadedScope='';
    const currentDay=()=>state.days.get(state.dateRange.from);
    function currentSelection(){
        const result=quoteSelection(currentDay(),state.selected);
        return result&&currentDay()?.scope===scope.value&&loadedScope===scope.value&&(!result.inquiry||allowInquiry)&&(fixedDuration===null||result.duration===fixedDuration)?result:null;
    }
    function redraw(){
        const selection=currentSelection();
        apply.disabled=state.loading||!selection||!validScope(scope.value)||court.value!==loadedCourt;
        apply.textContent=selection?.inquiry?'Применить время для уточнения':'Применить выбранное время';
        status.textContent=state.loading?'Загружаем расписание…':state.errors.size?'Не удалось загрузить расписание. Повторите попытку.':selection?
            clock(state.selected[0])+'–'+clock(state.selected.at(-1)+state.step)+' · '+selection.duration+' мин'+(selection.inquiry?' · Требуется уточнение':' · Стоимость рассчитывается отдельно'):
            fixedDuration!==null?'Выберите начало свободного диапазона на '+fixedDuration+' мин.':'Выберите непрерывные интервалы. Минимум '+(currentDay()?.minimum??'—')+' мин.';
        retry.hidden=!state.errors.size||state.loading;
    }
    function choose(slot){
        if(!expanded||state.loading||court.value!==loadedCourt||scope.value!==loadedScope||!validScope(scope.value)||slot.date!==state.dateRange.from)return;
        const day=currentDay();
        if(fixedDuration!==null){
            state.selected=fixedQuoteRange(day,slot.start,fixedDuration);
        }else state.selected=toggleQuoteSlot(day,state.selected,slot.start);
        redraw();
    }
    function close(){
        expanded=false;controller?.abort();controller=null;loadedCourt='';loadedScope='';state.selected=[];state.days=new Map();state.errors=new Map();state.loading=false;
        if(app){app.unmount();app=null;}
        root.hidden=true;date.disabled=true;apply.disabled=true;
    }
    async function load(){
        if(!expanded||!allowed(date.value))return;
        controller?.abort();
        const active=new AbortController();controller=active;
        const chosen=date.value, courtId=court.value, selectedScope=scope.value;
        loadedCourt='';loadedScope='';state.selected=[];state.days=new Map();state.errors=new Map();
        state.dateRange={from:chosen,to:chosen};state.loading=true;redraw();
        try{
            const result=await loadPublicDays({dayUrl:root.dataset.dayUrl,courtId,scope:selectedScope,timezone:root.dataset.timezone,dateRange:state.dateRange,signal:active.signal});
            if(active.signal.aborted||!expanded||court.value!==courtId||date.value!==chosen||scope.value!==selectedScope)return;
            const day=result.days.get(chosen);
            if(day){
                // This picker selects time only. It never opens event details.
                for(const [key,slot] of day.slots)day.slots.set(key,{...slot,event:null,...(!allowInquiry?{inquiryAllowed:false,selectable:slot.status==='available'&&slot.selectable===true&&!slot.stale}: {})});
                const slots=[...day.slots.values()];
                state.step=day.step;
                state.timeRange=slots.length?{from:clock(Math.min(...slots.map(s=>s.start))),to:clock(Math.max(...slots.map(s=>s.end)))}:{from:'00:00',to:'24:00'};
                loadedCourt=courtId;loadedScope=selectedScope;
            }
            state.days=result.days;state.errors=result.errors;
        }catch(error){
            if(active.signal.aborted||!expanded)return;
            state.errors=new Map([[chosen,'Не удалось загрузить расписание']]);
        }finally{
            if(!active.signal.aborted&&expanded){state.loading=false;redraw();}
        }
    }
    function open(){
        if(failed||!validScope(scope.value)||!court.value)return false;
        if(expanded){close();return true;}
        let limits;try{limits=bounds();}catch{return false;}
        expanded=true;root.hidden=false;date.disabled=false;
        date.min=limits.from;date.max=limits.to;
        const wanted=start.value.slice(0,10);
        date.value=allowed(wanted)?wanted:limits.from;
        state.dateRange={from:date.value,to:date.value};state.loading=true;
        try{
            app=createApp({setup(){return ()=>h(ScheduleStudio,{
                dateRange:state.dateRange,timeRange:state.timeRange,days:state.days,errors:state.errors,step:state.step,
                loading:state.loading,layout:'compact',showHeader:false,showVisibilityFilter:false,openInquiry:allowInquiry,
                selectedStarts:state.selected.map(s=>state.dateRange.from+'|'+s),onSelectSlot:choose,onRetry:load,
            });}});
            app.config.errorHandler=()=>queueMicrotask(()=>{failed=true;close();onUnavailable?.();});
            app.mount(host);void load();return true;
        }catch{failed=true;close();return false;}
    }
    date.addEventListener('change',()=>{if(allowed(date.value))void load();else close();});
    retry.addEventListener('click',()=>void load());
    apply.addEventListener('click',()=>{
        const selection=currentSelection();
        if(apply.disabled||!selection||state.loading||court.value!==selection.courtId||!validScope(scope.value))return;
        start.value=selection.startsAt;duration.value=String(selection.duration);
        close();onApply(selection);
    });
    scope.addEventListener('change',close);
    court.addEventListener('change',close);
    window.addEventListener('pagehide',close);
    return {open,close};
}
