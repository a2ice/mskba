import { addDays, rentalDefaults, summarizeRental, rangeSlots, eligibleRuns, eligibleInquiryRuns, groupRentalSlots, searchHorizon, searchCourtRange, chooseRentalCourt } from './venue-rental-search-logic.js';

function criteriaForDay(date, criteria) {
    return date >= criteria.from && date <= criteria.to ? criteria
        : {from:date, to:date, fromTime:'00:00', toTime:'23:59'};
}

const dialog = document.querySelector('[data-rental-search-dialog]');
const result = document.querySelector('[data-venue-day-dialog]');
if (dialog && result && !('eventRentalPricePreview' in dialog.dataset)) mountVenueRentalSearch(dialog, result);

export function mountVenueRentalSearch(dialog, result, {onApplyPrice = null, allowApply = true} = {}) {
    const field = selector => dialog.querySelector(selector);
    const form = field('[data-rental-search-form]'), from = field('[data-rental-from]'),
        fromTime = field('[data-rental-from-time]'), to = field('[data-rental-to]'),
        toTime = field('[data-rental-to-time]'), range = field('[data-rental-range]'),
        endFields = field('[data-rental-end-fields]'), error = field('[data-rental-search-error]'),
        next = field('[data-rental-search-next]');
    const courts = JSON.parse(dialog.dataset.courts || '[]');
    const availabilityCourts = JSON.parse(dialog.dataset.availabilityCourts || '[]');
    const backButton = field('[data-rental-search-back]');
    let wizardOrigin = false, resumeWizardDate = false;
    let pending = null, defaults, transfer = false, readOnly = Boolean(onApplyPrice && !allowApply), selectedCourt = '';
    function startAvailability(detail = {}) {
        wizardOrigin = false; resumeWizardDate = false;
        readOnly = true;
        selectedCourt = String(detail.courtId || '');
        open();
        if (detail.date && detail.date >= from.min && detail.date <= from.max) {
            from.value = detail.date;
            if (detail.time) fromTime.value = detail.time;
            resetEnd();
        }
    }
    dialog.addEventListener('mskba:availability-open', event => startAvailability(event.detail));
    function showError(message = '') {
        error.textContent = message;
        error.hidden = !message;
    }
    const choices=()=>readOnly ? availabilityCourts.filter(court=>!selectedCourt||String(court.id)===selectedCourt) : courts;
    function resetEnd() {
        to.min = from.value;
        const last=addDays(from.value,8);
        to.max = last < defaults.maxDate ? last : defaults.maxDate;
        to.value = addDays(from.value, 1) <= to.max ? addDays(from.value, 1) : from.value;
        toTime.value = '23:59';
    }
    function syncRange() {
        endFields.hidden = !range.checked;
        to.disabled = toTime.disabled = !range.checked;
        range.setAttribute('aria-expanded', String(range.checked));
    }
    function open(reset = true, prefill = {}) {
        field('[data-rental-search-title]').textContent = onApplyPrice ? 'Расписание и цены' : readOnly ? 'Занятость площадки' : 'Арендовать площадку';
        if (reset) {
            defaults = rentalDefaults(Date.now(), readOnly ? 0 : Number(dialog.dataset.lead), Number(dialog.dataset.step), dialog.dataset.timezone);
            from.min = defaults.today;
            const lastCalendarDay = Array.from(result.querySelectorAll('[data-venue-day-date]')).at(-1)?.dataset.venueDayDate;
            const fallback=lastCalendarDay||defaults.maxDate;
            defaults.fallbackMaxDate=fallback;
            defaults.maxDate=searchHorizon(choices(),fallback);
            from.max = defaults.maxDate;
            from.value = defaults.date;
            fromTime.value = defaults.time;
            if(onApplyPrice && prefill.date && prefill.date >= from.min && prefill.date <= from.max){from.value=prefill.date;if(prefill.time)fromTime.value=prefill.time;}
            range.checked = false;
            resetEnd();
            syncRange();
        }
        showError();
        if(backButton)backButton.disabled = !wizardOrigin;
        if (!dialog.open) dialog.showModal();
        field('[data-rental-search-close]').focus({preventScroll:true});
    }
    if (!onApplyPrice) document.addEventListener('click', event => {
        const availabilityButton = event.target.closest?.('[data-venue-availability-open]');
        if (availabilityButton) { event.preventDefault(); startAvailability(); return; }
        const button = event.target.closest?.('[data-venue-rental-open]');
        if (!button) return;
        event.preventDefault();
        readOnly = false; selectedCourt = '';
        const fromWizard = button.dataset.venuePlayOrigin === 'choice';
        const preserve = fromWizard && resumeWizardDate && defaults;
        resumeWizardDate = false;
        wizardOrigin = fromWizard;
        if(fromWizard)button.closest('dialog')?.close();
        open(!preserve);
    });
    from.addEventListener('change', () => {
        if (!from.value) return;
        fromTime.value = from.value === defaults.today
            ? (defaults.date === defaults.today ? defaults.time : '23:59') : '00:00';
        resetEnd();
        showError();
    });
    range.addEventListener('change', () => { if (range.checked && from.value) resetEnd(); syncRange(); showError(); });
    for (const input of [fromTime, to, toTime]) input.addEventListener('input', () => showError());
    backButton?.addEventListener('click', () => {
        if(!wizardOrigin)return;
        resumeWizardDate = true;
        pending?.abort();
        dialog.close();
        document.querySelector('[data-venue-play-dialog]')?.dispatchEvent(new CustomEvent('mskba:venue-play-return',{detail:{step:'choice'}}));
    });
    field('[data-rental-search-close]').addEventListener('click', () => dialog.close());
    let outside = false;
    dialog.addEventListener('pointerdown', event => { outside = event.target === dialog; });
    dialog.addEventListener('pointerup', event => { if (outside && event.target === dialog) dialog.close(); outside = false; });
    dialog.addEventListener('pointercancel', () => { outside = false; });
    dialog.addEventListener('close', () => {
        if (!transfer) pending?.abort();
        transfer = false;
    });
    form.addEventListener('keydown', event => {
        if (event.key !== 'Enter' || !['date','time'].includes(event.target.type)) return;
        event.preventDefault();
        const fields = [from, fromTime, range, to, toTime].filter(input => !input.disabled);
        (fields[fields.indexOf(event.target) + 1] || next).focus();
    });
    async function searchCourt(court, criteria, signal) {
        const effective=searchCourtRange(court,criteria,defaults.fallbackMaxDate);
        if(!effective)return {...court,days:[],outsideHorizon:true};
        const url = new URL(result.dataset.dayUrl, window.location.href);
        for (const [key, value] of Object.entries({
            venue_court_id: court.id, date: effective.from, search_until: effective.to,
            search_from_time: effective.fromTime, search_to_time: effective.toTime,
        })) url.searchParams.set(key, String(value));
        if (onApplyPrice) url.searchParams.set('price_preview_only','1');
        const response = await fetch(url, {credentials:'same-origin',headers:{Accept:'application/json'},cache:'no-store',signal});
        if (!response.ok) throw new Error('search');
        const data = await response.json();
        if (!Array.isArray(data.days)) throw new Error('search');
        return {...court, days:data.days, partialHorizon:effective.to!==criteria.to};
    }
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (pending) return;
        const criteria = {from:from.value,fromTime:fromTime.value,
            to:range.checked ? to.value : from.value,toTime:range.checked ? toTime.value : '23:59'};
        if (!form.reportValidity() || criteria.from < defaults.today || criteria.to > defaults.maxDate ||
            criteria.from > criteria.to || criteria.to > addDays(criteria.from,8) || (criteria.from === criteria.to && criteria.fromTime >= criteria.toTime && criteria.toTime !== '23:59')) {
            showError('Проверь даты и время: диапазон до девяти дней, конец позже начала.');
            return;
        }
        const searchCourts = choices();
        if (!searchCourts.length) { showError('У площадки пока нет доступных залов.'); return; }
        showError();
        const controller = new AbortController();
        pending = controller;
        next.disabled = true;
        next.textContent = 'Проверяем расписание…';
        try {
            const results = [];
            // One-date rental intent may fall forward within the existing
            // nine-day search limit; explicit ranges and previews stay exact.
            const extendedTo=addDays(criteria.from,8);
            const lookup=!onApplyPrice&&!readOnly&&!range.checked
                ? {...criteria,to:extendedTo<defaults.maxDate?extendedTo:defaults.maxDate}
                : criteria;
            // Limit concurrent requests, even when a venue has many halls.
            for (let index = 0; index < searchCourts.length; index += 3) {
                const batch = await Promise.allSettled(searchCourts.slice(index,index+3)
                    .map(court => searchCourt(court,lookup,controller.signal)));
                if (controller.signal.aborted) return;
                results.push(...batch.map((item, i) => item.status === 'fulfilled'
                    ? item.value : {...searchCourts[index+i], days:[], failed:true}));
            }
            if (controller.signal.aborted || !dialog.open) return;
            const relevant=results.filter(court=>!court.outsideHorizon);
            if(!relevant.length){showError('Выбранная дата за пределами периода просмотра залов.');return;}
            const days = relevant.flatMap(court => court.days);
            const preferred = !onApplyPrice&&!readOnly ? chooseRentalCourt(relevant,lookup) : null;
            const first = !onApplyPrice&&!readOnly
                ? (relevant.find(court=>String(court.id)===String(preferred?.courtId))||relevant[0])
                : (relevant.find(court=>court.days.some(day=>eligibleRuns(day,criteria).length))||relevant[0]);
            const horizonNote=results.some(court=>court.outsideHorizon||court.partialHorizon)?' Часть залов имеет более короткий период просмотра.':'';
            transfer = true;
            dialog.close();
            result.dispatchEvent(new CustomEvent('mskba:rental-search', {detail:{
                criteria, readOnly, courts:relevant, courtId:first.id,
                applyPrice:allowApply ? onApplyPrice : null,
                date:preferred?.date || (onApplyPrice||readOnly?first.days.find(day => eligibleRuns(day,criteria).length)?.date:null) || criteria.from,
                initialTime:preferred?.time || criteria.fromTime,
                note:(onApplyPrice ? (allowApply ? 'Выбери зал и интервалы, чтобы рассчитать ориентировочную стоимость. Бронь не создаётся.' : 'Просмотр расписания и цен. Изменение связанной аренды недоступно.') : readOnly ? 'Занятость по выбранным датам. Просмотр расписания не создаёт бронь.' : summarizeRental(days,criteria,results.some(court => court.failed)))+horizonNote,
                // Outside the original dates, browse the entire day without
                // changing the remembered request or its summary.
                filterSlots:data => rangeSlots(data, criteriaForDay(data.date, criteria)),
                eligibleSlots:data => eligibleRuns(data, criteriaForDay(data.date, criteria)),
                inquirySlots:data => !onApplyPrice&&!readOnly ? eligibleInquiryRuns(data,criteriaForDay(data.date,criteria)) : [],
                groupSlots:groupRentalSlots,
                back:() => open(false),
            }}));
        } finally {
            if (pending === controller) pending = null;
            next.disabled = false;
            next.textContent = 'Далее';
        }
    });
    function openDate(prefill){
        const date=prefill.date;
        const availableDates=[...result.querySelectorAll('[data-venue-day-date]')].map(node=>node.dataset.venueDayDate);
        const candidates=choices().filter(court=>typeof date==='string' && date>=availableDates[0] && date<=(court.calendarMaxDate||availableDates.at(-1)));
        if(!onApplyPrice||!candidates.length){open(true,prefill);return;}
        const first=candidates.find(court=>String(court.id)===String(prefill.courtId))||candidates[0];
        if(!first){open(true,prefill);return;}
        const criteria={from:date,to:date,fromTime:prefill.time||'00:00',toTime:'23:59'};
        result.dispatchEvent(new CustomEvent('mskba:rental-search',{detail:{
            criteria,readOnly,courts:candidates,courtId:first.id,date,direct:true,initialTime:criteria.fromTime,
            applyPrice:allowApply?onApplyPrice:null,
            note:allowApply?'Выбери зал и интервалы, чтобы рассчитать ориентировочную стоимость. Бронь не создаётся.':'Просмотр расписания и цен.',
            filterSlots:data=>rangeSlots(data,criteriaForDay(data.date,criteria)),
            eligibleSlots:data=>eligibleRuns(data,criteriaForDay(data.date,criteria)),
            groupSlots:groupRentalSlots,back:()=>open(true,prefill),
        }}));
    }
    return {open,openDate};
}
