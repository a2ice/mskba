import { createApp, h, shallowReactive } from 'vue';
import ScheduleStudio from './ScheduleStudio.vue';
import { projectPublicDay } from './public-projection.js';
import { groupDayBookingSlots } from '../venue-day-booking-groups.js';

const clock = minute => String(Math.floor(minute / 60)).padStart(2, '0') + ':' + String(minute % 60).padStart(2, '0');

// The existing controller owns the authoritative quote, selection, auth resume
// and booking/event actions. This presentation bridge does not submit commands.
export function mountDayDialogGrid(grid, payload, { onSelect, onOccupied, onError }) {
    const day = projectPublicDay(payload, payload.date, payload.venue_court_id);
    if (!day.slots.size) return null;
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
    const state = shallowReactive({ selectedStarts: [] });
    const host = document.createElement('div');
    host.className = 'schedule-studio-day-host';
    let failed = false, disposed = false;
    const app = createApp({setup() { return () => h(ScheduleStudio,{
        dateRange:{from:day.date,to:day.date}, timeRange:{from:clock(starts[0]),to:clock(starts.at(-1)+day.step)},
        days:new Map([[day.date,day]]), step:day.step, layout:'day',
        showHeader:false, showDayHeaders:false, showLegend:false, openOccupied:true, openInquiry:true,
        selectedStarts:state.selectedStarts,
        onSelectSlot:slot=>{const index=rawIndexes.get(clock(slot.start));if(index!==undefined)onSelect(index);},
        onOpenEvent:slot=>{const first=bookedIndexes.get(clock(slot.start));if(first!==undefined)onOccupied(first);},
    });}});
    app.config.errorHandler = error => {
        failed = true;
        // Defer cleanup until Vue has finished the current render.
        queueMicrotask(() => { if (!disposed) { dispose(); onError?.(error); } });
    };
    const previous = [...grid.children];
    function dispose(){
        if(disposed)return;
        disposed=true;
        app.unmount();host.remove();grid.classList.remove('has-schedule-studio');
        for(const child of previous)child.hidden=false;
    }
    try {
        grid.append(host);
        app.mount(host);
        if(failed){dispose();return null;}
        for(const child of previous)child.hidden=true;
        grid.classList.add('has-schedule-studio');
    }catch(error){dispose();onError?.(error);return null;}
    return {
        updateSelection(indexes) {
            state.selectedStarts = indexes.map(index => {
                const slot=payload.slots[index];if(!slot)return '';
                const [hour,minute]=slot.starts_at.split(':').map(Number);
                return day.date+'|'+(hour*60+minute);
            });
        },
        dispose,
    };
}
