import { createApp, h, shallowReactive } from 'vue';
import ScheduleStudio from './ScheduleStudio.vue';
import { scheduleDates } from './calendar.js';
import { projectDayDialog } from './day-dialog-context.js';
import { groupDayBookingSlots } from '../venue-day-booking-groups.js';

const clock = minute => String(Math.floor(minute / 60)).padStart(2, '0') + ':' + String(minute % 60).padStart(2, '0');

// The existing controller owns the authoritative quote, selection, auth resume
// and booking/event actions. This presentation bridge does not submit commands.
export function mountDayDialogGrid(grid, payload, { onSelect, onOccupied, onError, readOnly=false, allowInquiry=true, showOccupiedDetails=true, showKnownUnknownPrices=false, range=null, navigation=null, loadDay=null, loadDays=null, onNavigate=null, onOtherDate=null, signal=null, scroll=null }) {
    const day = projectDayDialog(payload, {readOnly,allowInquiry,showOccupiedDetails});
    const dates=scheduleDates(range??{from:day.date,to:day.date},31);
    if(!dates.includes(day.date))throw new Error('Invalid active calendar date');
    const starts = [...day.slots.keys()].sort((a,b) => a-b);
    const groups = groupDayBookingSlots(payload.slots);
    const bookedIndexes = new Map();
    for (const group of groups) {
        if (group.first.status !== 'booked') continue;
        for (let index = group.firstIndex; index <= group.lastIndex; index++) {
            bookedIndexes.set(payload.slots[index].starts_at, group.first.starts_at);
        }
    }
    const rawIndexes = new Map(payload.slots.map((slot,index) => [slot.starts_at,index]));
    const state = shallowReactive({ selectedStarts: [],days:new Map([[day.date,day]]),errors:new Map(),pendingDates:(loadDay||loadDays)?dates.filter(date=>date!==day.date):[],timeRange:starts.length?{from:clock(starts[0]),to:clock(starts.at(-1)+day.step)}:{from:'00:00',to:'24:00'} });
    const host = document.createElement('div');
    host.className = 'schedule-studio-day-host';
    let failed = false, disposed = false;
    const app = createApp({setup() { return () => h(ScheduleStudio,{
        dateRange:{from:dates[0],to:dates.at(-1)},timeRange:state.timeRange,
        days:state.days,errors:state.errors,pendingDates:state.pendingDates,step:day.step,layout:'dialog',navigation,activeDate:day.date,
        showHeader:false,showDayHeaders:true,showLegend:true, openOccupied:showOccupiedDetails&&!readOnly, openInquiry:allowInquiry&&!readOnly,
        showKnownUnknownPrices,
        selectedStarts:state.selectedStarts,
        onNavigate,onRetry:loadNeighbors,
        onSelectSlot:slot=>{if(slot.date!==day.date){onOtherDate?.(slot,'select');return;}const index=rawIndexes.get(clock(slot.start));if(index!==undefined)onSelect(index);},
        onOpenEvent:slot=>{if(slot.date!==day.date){onOtherDate?.(slot,'occupied');return;}const first=bookedIndexes.get(clock(slot.start));if(first!==undefined)onOccupied(first);},
    });}});
    app.config.errorHandler = error => {
        failed = true;
        // Defer cleanup until Vue has finished the current render.
        queueMicrotask(() => { if (!disposed) { dispose(); onError?.(error); } });
    };
    let loadGeneration=0,minStart=starts[0]??Infinity,maxEnd=starts.length?starts.at(-1)+day.step:0;
    async function loadNeighbors(){
        if((!loadDay&&!loadDays)||disposed||signal?.aborted)return;
        const generation=++loadGeneration;
        const pending=dates.filter(date=>date!==day.date&&!state.days.has(date));
        state.pendingDates=pending;
        const active=()=>!disposed&&!signal?.aborted&&generation===loadGeneration;
        function accept(date,raw){
            if(!active())return;
            if(raw.date!==date||String(raw.venue_court_id)!==String(payload.venue_court_id)||raw.step_minutes!==day.step||raw.scope!==payload.scope||raw.timezone!==payload.timezone)throw new Error('Calendar context changed');
            const projected=projectDayDialog(raw,{readOnly,allowInquiry,showOccupiedDetails});
            state.days=new Map([...state.days,[date,projected]]);
            const previousMin=minStart,previousMax=maxEnd;
            for(const slot of projected.slots.values()){minStart=Math.min(minStart,slot.start);maxEnd=Math.max(maxEnd,slot.end);}
            if(Number.isFinite(minStart)&&(minStart!==previousMin||maxEnd!==previousMax))state.timeRange={from:clock(minStart),to:clock(maxEnd)};
            const errors=new Map(state.errors);errors.delete(date);state.errors=errors;
            state.pendingDates=state.pendingDates.filter(value=>value!==date);
        }
        function fail(date){
            if(!active())return;
            state.errors=new Map([...state.errors,[date,'Не удалось загрузить расписание']]);
            state.pendingDates=state.pendingDates.filter(value=>value!==date);
        }
        if(loadDays){
            try{
                await loadDays(dates.filter(date=>!pending.includes(date)),(date,raw)=>{
                    try{accept(date,raw);}catch{fail(date);}
                });
                if(active())for(const date of pending)if(!state.days.has(date))fail(date);
            }catch{for(const date of pending)fail(date);}
            return;
        }
        let next=0;
        async function worker(){
            while(next<pending.length&&active()){
                const date=pending[next++];
                try{accept(date,await loadDay(date));}catch{fail(date);}
            }
        }
        await Promise.all([worker(),worker()]);
    }
    const previous = [...grid.children].map(child=>({child,hidden:child.hidden}));
    function dispose(){
        if(disposed)return;
        disposed=true;
        app.unmount();host.remove();grid.classList.remove('has-schedule-studio');
        for(const {child,hidden} of previous)child.hidden=hidden;
    }
    try {
        grid.append(host);
        app.mount(host);
        if(failed){dispose();return null;}
        for(const {child} of previous)child.hidden=true;
        grid.classList.add('has-schedule-studio');
        const scroller=host.querySelector('.schedule-studio__scroll');
        if(scroller){
            if(scroll){scroller.scrollLeft=scroll.left;scroller.scrollTop=scroll.top;}
            else{
                const header=host.querySelector('[data-day-header="'+day.date+'"]');
                const axis=host.querySelector('.schedule-studio__axis');
                if(header&&axis)scroller.scrollLeft=Math.max(0,header.offsetLeft-axis.offsetWidth);
            }
        }
        void loadNeighbors();
    }catch(error){dispose();onError?.(error);return null;}
    return {
        scrollPosition(){const el=host.querySelector('.schedule-studio__scroll');return el?{left:el.scrollLeft,top:el.scrollTop}:null;},
        updateSelection(indexes) {
            state.selectedStarts = indexes.map(index => {
                const slot=payload.slots[index];if(!slot)return '';
                const [hour,minute]=slot.starts_at.split(':').map(Number);
                return day.date+'|'+(hour*60+minute);
            });
            // Opening the contextual drawer changes the viewport. Keep the
            // selected slot visible without moving the outer dialog or page.
            if(state.selectedStarts.length)requestAnimationFrame(()=>{
                if(disposed)return;
                const cell=[...host.querySelectorAll('td.is-selected')].at(-1);
                const scroller=host.querySelector('.schedule-studio__scroll');
                if(!cell||!scroller)return;
                const rect=cell.getBoundingClientRect(),box=scroller.getBoundingClientRect();
                const headers=host.querySelector('thead')?.getBoundingClientRect();
                const axis=host.querySelector('.schedule-studio__axis')?.getBoundingClientRect();
                if(rect.bottom>box.bottom)scroller.scrollTop+=rect.bottom-box.bottom;
                else if(headers&&rect.top<headers.bottom)scroller.scrollTop-=headers.bottom-rect.top;
                if(rect.right>box.right)scroller.scrollLeft+=rect.right-box.right;
                else if(axis&&rect.left<axis.right)scroller.scrollLeft-=axis.right-rect.left;
            });

        },
        dispose,
    };
}
