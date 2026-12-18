import {shortDate} from '../public-date.js';
import {createApp,h,shallowReactive} from 'vue';
import ScheduleStudio from './ScheduleStudio.vue';
import {loadPublicDays} from './public-projection.js';
import {calendarBounds,isScheduleDate,studioWindow} from './calendar.js';
import {toggleQuoteSlot,quoteSelection,fixedQuoteRange} from './quote-selection.js';

const validScope=value=>['whole','half_a','half_b'].includes(value);
const clock=minute=>String(Math.floor(minute/60)).padStart(2,'0')+':'+String(minute%60).padStart(2,'0');

export function mountQuoteCalendar(root,{court,start,duration,scope,onApply,onUnavailable,allowInquiry=true,fixedDuration=null,reloadOnParameterChange=false}){
    const host=root.querySelector('[data-quote-calendar-host]');
    const date=root.querySelector('[data-quote-calendar-date]');
    const apply=root.querySelector('[data-quote-calendar-apply]');
    const status=root.querySelector('[data-quote-calendar-status]');
    const retry=root.querySelector('[data-quote-calendar-retry]');
    if(!host||!date||!apply||!status||!retry||!root.dataset.timezone)return null;
    const bounds=()=>calendarBounds(root.dataset.from,court.selectedOptions[0]?.dataset.calendarMaxDate||root.dataset.to);
    const allowed=value=>{try{const {from,to}=bounds();return isScheduleDate(value)&&value>=from&&value<=to;}catch{return false;}};
    try{bounds();}catch{return null;}
    const state=shallowReactive({dateRange:{from:root.dataset.from,to:root.dataset.from},days:new Map(),errors:new Map(),loading:false,step:30,timeRange:{from:'07:00',to:'24:00'},selected:[],activeDate:root.dataset.from});
    let app=null,controller=null,expanded=false,failed=false,loadedCourt='',loadedScope='';
    const currentDay=()=>state.days.get(state.activeDate);
    function currentSelection(){
        const result=quoteSelection(currentDay(),state.selected);
        return result&&currentDay()?.scope===scope.value&&loadedScope===scope.value&&(!result.inquiry||allowInquiry)&&(fixedDuration===null||result.duration===fixedDuration)?result:null;
    }
    function redraw(){
        const selection=currentSelection();
        apply.disabled=state.loading||!selection||!validScope(scope.value)||court.value!==loadedCourt;
        apply.textContent=selection?.inquiry?'Применить время для уточнения':'Применить выбранное время';
        const stale=currentDay()?.stale||currentDay()?.refreshState==='failed'
            ||[...(currentDay()?.slots.values()??[])].some(slot=>slot.stale);
        status.textContent=state.loading?'Загружаем расписание…':selection?
            shortDate(state.activeDate)+' · '+clock(state.selected[0])+'–'+clock(state.selected.at(-1)+state.step)+' · '+selection.duration+' мин'+(selection.inquiry?' · Требуется уточнение':' · Стоимость рассчитывается отдельно'):
            stale?'Актуальность части расписания не подтверждена. Обновите расписание или выберите другое время.':
            state.errors.size?'Часть расписания недоступна. Можно выбрать загруженный день или повторить загрузку.':fixedDuration!==null?'Выберите начало свободного диапазона на '+fixedDuration+' мин.':'Выберите непрерывные интервалы. Минимум '+(currentDay()?.minimum??'—')+' мин.';
        retry.hidden=false;retry.disabled=state.loading;
    }
    function choose(slot){
        if(!expanded||state.loading||court.value!==loadedCourt||scope.value!==loadedScope||!validScope(scope.value))return;
        const target=state.days.get(slot.date);
        if(!target||target.scope!==scope.value||target.step!==state.step)return;
        if(slot.date!==date.value){date.value=slot.date;state.activeDate=slot.date;state.selected=[];}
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
    async function load({force=false}={}){
        if(!expanded||!allowed(date.value))return;
        controller?.abort();
        const active=new AbortController();controller=active;
        const chosen=date.value, courtId=court.value, selectedScope=scope.value;state.activeDate=chosen;
        loadedCourt='';loadedScope='';state.selected=[];state.days=new Map();state.errors=new Map();
        const limits=bounds();state.dateRange=studioWindow(limits.from,limits.to,chosen,state.dateRange);state.loading=true;redraw();
        try{
            const result=await loadPublicDays({dayUrl:root.dataset.dayUrl,courtId,scope:selectedScope,timezone:root.dataset.timezone,dateRange:state.dateRange,signal:active.signal,...(force?{cache:null}:{})});
            if(active.signal.aborted||!expanded||court.value!==courtId||date.value!==chosen||scope.value!==selectedScope)return;
            const day=result.days.get(chosen)??[...result.days.values()][0];
            if(day){
                // This picker selects time only. It never opens event details.
                for(const candidate of result.days.values())for(const [key,slot] of candidate.slots)candidate.slots.set(key,{...slot,event:null,...(!allowInquiry?{inquiryAllowed:false,selectable:slot.status==='available'&&slot.selectable===true&&!slot.stale}: {})});
                for(const [key,candidate] of result.days){if(candidate.step!==day.step){result.days.delete(key);result.errors.set(key,'Шаг расписания изменился');}}
                const slots=[...result.days.values()].flatMap(candidate=>[...candidate.slots.values()]);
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
    function open(force=false){
        if(failed||!validScope(scope.value)||!court.value)return false;
        if(expanded){close();return true;}
        let limits;try{limits=bounds();}catch{return false;}
        expanded=true;root.hidden=false;date.disabled=false;
        date.min=limits.from;date.max=limits.to;
        const wanted=start.value.slice(0,10);
        date.value=allowed(wanted)?wanted:limits.from;
        state.dateRange=studioWindow(limits.from,limits.to,date.value);state.loading=true;
        try{
            app=createApp({setup(){return ()=>h(ScheduleStudio,{
                dateRange:state.dateRange,timeRange:state.timeRange,days:state.days,errors:state.errors,step:state.step,
                loading:state.loading,layout:'compact',showHeader:false,showVisibilityFilter:true,openInquiry:allowInquiry,navigation:bounds(),activeDate:state.activeDate,
                selectedStarts:state.selected.map(s=>state.activeDate+'|'+s),onSelectSlot:choose,onRetry:()=>void load({force:true}),onNavigate:chosen=>{if(allowed(chosen)){date.value=chosen;state.dateRange=studioWindow(bounds().from,bounds().to,chosen);void load();}},
            });}});
            app.config.errorHandler=()=>queueMicrotask(()=>{failed=true;close();onUnavailable?.();});
            app.mount(host);void load({force});return true;
        }catch{failed=true;close();return false;}
    }
    date.addEventListener('change',()=>{if(allowed(date.value))void load();else close();});
    retry.addEventListener('click',()=>void load({force:true}));
    apply.addEventListener('click',()=>{
        const selection=currentSelection();
        if(apply.disabled||!selection||state.loading||court.value!==selection.courtId||!validScope(scope.value))return;
        start.value=selection.startsAt;duration.value=String(selection.duration);
        close();onApply(selection);
    });
    let parameterReloadPending=false;
    function updateParameters(){
        if(!expanded)return;
        if(!reloadOnParameterChange){close();return;}
        // Invalidate immediately, then wait for the other synchronous change
        // handlers (the hall can also change the selected scope and duration).
        controller?.abort();
        loadedCourt='';loadedScope='';state.selected=[];state.loading=true;redraw();
        if(parameterReloadPending)return;
        parameterReloadPending=true;
        queueMicrotask(()=>{
            parameterReloadPending=false;
            if(!expanded)return;
            if(!validScope(scope.value)||!court.value){close();return;}
            let limits;try{limits=bounds();}catch{close();onUnavailable?.();return;}
            date.min=limits.from;date.max=limits.to;
            if(!allowed(date.value))date.value=limits.from;
            void load();
        });
    }
    function refresh(){
        if(!expanded)return open(true);
        void load({force:true});
        return true;
    }
    scope.addEventListener('change',updateParameters);
    court.addEventListener('change',updateParameters);
    window.addEventListener('pagehide',close);
    return {open,close,refresh};
}
