import {mountQuoteCalendar} from './schedule-studio/quote-calendar.js';

for(const form of document.querySelectorAll('[data-rental-reschedule]')){
    const root=form.querySelector('[data-reschedule-calendar]');
    const open=form.querySelector('[data-reschedule-open]');
    const court=form.elements.namedItem('venue_court_id'),start=form.elements.namedItem('starts_at');
    const duration=form.elements.namedItem('duration_minutes'),scope=form.elements.namedItem('scope');
    const confirmed=form.elements.namedItem('confirmed');
    const note=form.querySelector('[data-reschedule-note]');
    if(!root||!open||!court||!start||!duration||!scope||!confirmed)continue;
    const setNote=message=>{if(note){note.textContent=message;note.hidden=!message;}};
    const fallback=()=>{setNote('Расписание недоступно. Укажите новое начало вручную.');start.focus();};
    const fixedDuration=Number(duration.value);
    if(!Number.isInteger(fixedDuration)||fixedDuration<1||fixedDuration>1440)continue;
    const picker=mountQuoteCalendar(root,{court,start,duration,scope,allowInquiry:false,fixedDuration,
        onApply(){confirmed.checked=false;setNote('Новое время выбрано. Для переноса подтвердите действие; сервер повторно проверит доступность и условия.');confirmed.focus();},
        onUnavailable:fallback,
    });
    if(!picker)continue;
    open.hidden=false;
    open.addEventListener('click',()=>{if(!picker.open())fallback();});
    start.addEventListener('input',()=>{confirmed.checked=false;setNote('');});
}
