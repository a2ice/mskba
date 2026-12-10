<script setup>
import { computed, ref, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';
import PriceChangeInfo from './PriceChangeInfo.vue';
import SlotInfo from './SlotInfo.vue';
import {claimable} from './external-claim-selection.js';
import { scheduleDates, scheduleRows, weekColumns, shiftStudioWindow, studioRowWindow, isScheduleDate } from './calendar.js';
import { cellAt, cellCategory, isJoinable, matchesVisibility } from './public-projection.js';

const props = defineProps({
    dateRange: {type: Object, required: true},
    timeRange: {type: Object, default: () => ({from:'00:00',to:'24:00'})},
    days: {type: Map, required: true},
    errors: {type: Map, default: () => new Map()},
    step: {type: Number, default: 30},
    venueName: {type: String, default: ''},
    courtName: {type: String, default: ''},
    layout: {type: String, default: 'embedded'},
    showHeader: {type: Boolean, default: true},
    showVisibilityFilter: {type: Boolean, default: true},
    showPrices: {type: Boolean, default: true},
    showKnownUnknownPrices: {type: Boolean, default: false},
    showLegend: {type: Boolean, default: true},
    loading: {type: Boolean, default: false},
    selectedStarts: {type: Array, default: () => []},
    openOccupied: {type: Boolean, default: false},
    allowExternalClaim: {type: Boolean, default: false},
    openInquiry: {type: Boolean, default: false},
    showDayHeaders: {type: Boolean, default: true},
    navigation: {type:Object,default:null},
    rentalToolbar: {type:Boolean,default:false},
    singleDay: {type:Boolean,default:false},
    courtOptions: {type:Array,default:()=>[]},
    selectedCourt: {type:String,default:''},
    initialTime: {type:String,default:''},
    activeDate: {type:String,default:''},
    pendingDates: {type:Array,default:()=>[]},
    selectionInfo: {type:Object,default:null},
    mode: {type: String, default: 'view'},
    priceScope: {type: String, default: 'whole'},
    managementField: {type: String, default: 'price'},
    currency: {type: String, default: 'RUB'},
    currencyExponent: {type: Number, default: 2},
});
const emit = defineEmits(['select-slot','open-event','retry','navigate','clear-selection','change-court','refresh','select-external-claim','open-external-claim','open-claim-conversation']);
const filters = computed(()=>[{id:'all',label:'Все'},{id:'free',label:'Свободные'},{id:'busy',label:'Занятые'},{id:'join',label:'Присоединиться'},...(props.openInquiry?[{id:'clarify',label:'Уточнить'}]:[])]);
const filter = ref('all');
function toggleFilter(id){filter.value=filter.value===id?'all':id;}
const hoveredGroup = ref(null);
const focusedGroup = ref(null);
watch([filter, () => props.days, () => props.loading], () => { hoveredGroup.value = null; focusedGroup.value = null; });
watch(() => props.showVisibilityFilter, shown => {if (!shown) filter.value = 'all';});
watch(filters, values=>{if(!values.some(item=>item.id===filter.value))filter.value='all';});
const dates = computed(() => scheduleDates(props.dateRange,31));
const weeks = computed(() => weekColumns(dates.value));
const previousDate=computed(()=>props.navigation?shiftStudioWindow(props.navigation,props.dateRange,-1,props.singleDay?1:31):null);
const nextDate=computed(()=>props.navigation?shiftStudioWindow(props.navigation,props.dateRange,1,props.singleDay?1:31):null);
function navigate(date,window=false){if(date&&!props.loading)emit('navigate',date,{window});}
const rows = computed(() => scheduleRows(props.step, props.timeRange));
const clock = value => String(Math.floor(value/60)).padStart(2,'0')+':'+String(value%60).padStart(2,'0');
const formatter = new Intl.DateTimeFormat('ru-RU',{day:'numeric',month:'short',timeZone:'UTC'});
const weekdays = new Intl.DateTimeFormat('ru-RU',{weekday:'short',timeZone:'UTC'});
const selectedDateFormatter = new Intl.DateTimeFormat('ru-RU',{day:'numeric',month:'short',year:'numeric',timeZone:'UTC'});
const dayDate = date => new Date(date+'T00:00:00Z');
const selectedDateLabel = date => isScheduleDate(date) ? selectedDateFormatter.format(dayDate(date)).replace(/\s*г\.$/u,'') : (typeof date==='string'?date:'');
const dateLabels=computed(()=>new Map(dates.value.map(date=>[date,formatter.format(dayDate(date))])));
const labelDate = date => dateLabels.value.get(date)??formatter.format(dayDate(date));
const money = computed(()=>new Intl.NumberFormat('ru-RU',{style:'currency',currency:props.currency,minimumFractionDigits:0,maximumFractionDigits:props.currencyExponent}));
const pendingDays=computed(()=>new Set(props.pendingDates));
const selectedKeys=computed(()=>new Set(props.selectedStarts));
const labels = {free:'Свободно',busy:'Занято',request:'Уточняется',unknown:'Не определено',closed:'Недоступно'};
const cells = computed(() => {
    const amounts=new Map(), formatAmount=minor=>{
        if(!amounts.has(minor))amounts.set(minor,money.value.format(minor/10**props.currencyExponent));
        return amounts.get(minor);
    };
    const metadata=new Map(dates.value.map(date=>[date,{weekStart:dayDate(date).getUTCDay()===1,pending:pendingDays.value.has(date),label:labelDate(date)}]));
    return rows.value.map(row => ({...row, cells:dates.value.map(date => {
    const slot = cellAt(props.days.get(date),row);
    const previous = props.days.get(date)?.slots.get(row.start-props.step);
    const first = !slot?.groupKey || slot.groupKey !== previous?.groupKey || row.start === rows.value[0]?.start;
    const category = cellCategory(slot);
    const joinable = props.mode==='view'&&isJoinable(slot);
    const event = slot?.event;
    const indicativePrice = props.mode==='view'&&props.showKnownUnknownPrices&&props.showPrices&&category==='unknown'&&slot?.stale===false&&slot.priceMinor!=null ? formatAmount(slot.priceMinor) : null;
    const amount=props.mode==='edit'?slot?.tariffs?.[props.priceScope]?.minor:slot?.priceMinor;
    const title = pendingDays.value.has(date)?'…':props.mode==='edit' && props.managementField==='hours' && slot ? (slot.hoursOpen===null?'Не задан':slot.hoursOpen?'Открыт':'Закрыт') : props.mode==='edit' && props.showPrices && amount!=null ? formatAmount(amount) : event && first ? event.title
        : ['free','request'].includes(category) && props.showPrices && slot?.priceMinor != null ? formatAmount(slot.priceMinor)
        : slot?.groupKey && !first ? '' : category==='closed'?'—':labels[category];
    return {date,row,slot,category,first,joinable,title,indicativePrice,...metadata.get(date),inherited:props.mode==='edit' && props.managementField!=='occupancy' && slot?.courtContext && (props.managementField==='hours' ? slot?.hoursLevel==='venue' : slot?.tariffs?.[props.priceScope]?.level==='venue'),protected:props.mode==='edit'&&slot?.protected,hidden:props.mode==='view'&&!matchesVisibility(slot,filter.value)};
})}));
});
const empty = computed(() => !props.loading && cells.value.every(row=>row.cells.every(cell=>cell.hidden)));
function activate(cell,event) {
    if(cell.hidden || props.loading || !cell.slot)return;
    if(props.mode==='edit'){emit('select-slot',cell.slot,{extend:event?.shiftKey===true});return;}
    if(props.allowExternalClaim&&!cell.slot.ownedRentalAllowed&&cell.slot.ownClaim?.url){if(selectedKeys.value.size&&!selectedKeys.value.has(cell.date+'|'+cell.row.start))return;emit('open-claim-conversation',cell.slot);return;}
    if(props.allowExternalClaim&&claimable(cell.slot)){emit('select-external-claim',cell.slot);return;}
    if(cell.slot.event || (props.openOccupied && cell.category==='busy'))emit('open-event',cell.slot);
    else if(cell.slot.selectable||(props.openInquiry&&cell.slot.inquiryAllowed))emit('select-slot',cell.slot);
}
// Only highlight a server-provided group, never infer a booking from adjacent cells.
function groupOf(cell) { return !props.loading && !cell.hidden && cell.category === 'busy' ? cell.slot?.groupKey || null : null; }
function hoverGroup(cell, event) { if (event.pointerType !== 'touch') hoveredGroup.value = groupOf(cell); }
function leaveGroup() { hoveredGroup.value = null; }
function focusGroup(cell) { focusedGroup.value = groupOf(cell); }
function blurGroup() { focusedGroup.value = null; }
function groupHighlighted(cell) { const key = groupOf(cell); return key !== null && (key === hoveredGroup.value || key === focusedGroup.value); }
function actionable(cell) {return Boolean(!cell.hidden&&!props.loading&&((props.mode==='edit'&&cell.slot)||cell.slot?.event||(props.allowExternalClaim&&(claimable(cell.slot)||cell.slot?.ownClaim?.url))||cell.slot?.selectable||(props.openInquiry&&cell.slot?.inquiryAllowed)||(props.openOccupied&&cell.category==='busy')));}
function infoLines(cell){
    const event=cell.slot?.event,claims=cell.slot?.claims||[];
    return [...(event?[event.title,event.type,event.status,event.confirmedCount!=null?'Участники: '+event.confirmedCount+(event.maxParticipants!=null?' / '+event.maxParticipants:''):'',event.description]:[]),...claims.map(c=>(c.mine?'Ваша заявка: ':'Заявка на внешнюю аренду: ')+c.label)].filter(Boolean);
}
function quietUnknown(cell){return props.mode==='view'&&cell.category==='unknown'&&!cell.pending;}
function accessible(cell) {return [cell.label,clock(cell.row.start)+'–'+clock(cell.row.end),cell.pending?'Загрузка':cell.slot?.event?.title||labels[cell.category],cell.indicativePrice?'Тариф '+cell.indicativePrice:'',cell.slot?.previousPriceMinor!=null?'Цена изменилась: '+cell.title:'',props.openInquiry&&cell.slot?.inquiryAllowed?'Уточнить доступность':'',cell.joinable?'Можно присоединиться':'',props.allowExternalClaim&&claimable(cell.slot)?'Выбрать для подтверждения внешней аренды':'',props.mode==='edit'&&cell.slot?.inquiryCount>0?'Активных уточнений: '+cell.slot.inquiryCount:''].filter(Boolean).join(', ');}
// Dense public grids only. Keep the editor's range selection and deep links
// unchanged. Small grids retain native full table keyboard traversal.
const scroller=ref(null),scrollTop=ref(0),viewportHeight=ref(680),rowHeight=ref(37);
const virtualized=computed(()=>props.mode==='view'&&rows.value.length*dates.value.length>2000);
const rowWindow=computed(()=>virtualized.value?studioRowWindow(rows.value.length,scrollTop.value,viewportHeight.value,rowHeight.value):{from:0,to:rows.value.length,top:0,bottom:0});
const renderedCells=computed(()=>cells.value.slice(rowWindow.value.from,rowWindow.value.to));
let scrollFrame=0,observer;
function measureViewport(){
    const el=scroller.value;if(!el)return;
    const height=Number.parseFloat(getComputedStyle(el.closest('.schedule-studio')).getPropertyValue('--ss-row'));
    if(Number.isFinite(height)&&height>0)rowHeight.value=height;
    viewportHeight.value=el.clientHeight||680;scrollTop.value=el.scrollTop;
}
function onScroll(){
    if(!virtualized.value||scrollFrame)return;
    scrollFrame=requestAnimationFrame(()=>{
        scrollFrame=0;
        const el=scroller.value;if(!el)return;
        // Don't leave keyboard focus on a row removed by manual scrolling.
        const current=document.activeElement?.closest?.('td[data-start]');
        const next=studioRowWindow(rows.value.length,el.scrollTop,el.clientHeight,rowHeight.value);
        if(current&&el.contains(current)){
            const index=rows.value.findIndex(row=>row.start===Number(current.dataset.start));
            if(index<next.from||index>=next.to)el.focus({preventScroll:true});
        }
        scrollTop.value=el.scrollTop;
    });
}
onMounted(()=>{
    measureViewport();
    if(props.initialTime && /^\d{2}:\d{2}$/.test(props.initialTime)&&scroller.value){
        const [h,m]=props.initialTime.split(':').map(Number);
        const index=rows.value.findIndex(row=>row.end>h*60+m);
        if(index>=0){scroller.value.scrollTop=Math.max(0,index*rowHeight.value);scrollTop.value=scroller.value.scrollTop;}
    }
    if(typeof ResizeObserver!=='undefined'&&scroller.value){observer=new ResizeObserver(measureViewport);observer.observe(scroller.value);}
});
onBeforeUnmount(()=>{observer?.disconnect();if(scrollFrame)cancelAnimationFrame(scrollFrame);});
watch([virtualized,()=>props.step,()=>props.layout,()=>props.timeRange],()=>nextTick(measureViewport));
async function keyboardTraversal(event){
    if(!virtualized.value||event.key!=='Tab'||event.altKey||event.ctrlKey||event.metaKey)return;
    const el=scroller.value,td=event.target.closest?.('td[data-start][data-date]');
    if(!el||!td||!el.contains(td))return;
    const width=dates.value.length, rowIndex=rows.value.findIndex(row=>row.start===Number(td.dataset.start));
    const colIndex=dates.value.indexOf(td.dataset.date);
    if(rowIndex<0||colIndex<0)return;
    const direction=event.shiftKey?-1:1;
    for(let i=rowIndex*width+colIndex+direction;i>=0&&i<rows.value.length*width;i+=direction){
        const r=Math.floor(i/width),cell=cells.value[r].cells[i%width];
        if(!actionable(cell))continue;
        if(r>=rowWindow.value.from&&r<rowWindow.value.to)return; // native Tab
        event.preventDefault();
        el.scrollTop=Math.max(0,r*rowHeight.value);scrollTop.value=el.scrollTop;
        await nextTick();
        el.querySelector('td[data-date="'+cell.date+'"][data-start="'+cell.row.start+'"] button')?.focus({preventScroll:true});
        return;
    }
}

</script>

<template>
    <section class="schedule-studio" :class="['schedule-studio--'+layout,'schedule-studio--'+mode,{'is-virtualized':virtualized,'has-rental-toolbar':rentalToolbar,'is-single-day':singleDay}]" :aria-busy="loading">
        <header v-if="showHeader" class="schedule-studio__header">
            <div><h2>Расписание</h2><p v-if="venueName || courtName" class="muted">{{ [venueName,courtName].filter(Boolean).join(' · ') }}</p></div>
            <span class="muted">{{ step }} мин</span>
        </header>
        <nav v-if="navigation" class="schedule-studio__navigation" aria-label="Период расписания">
            <button type="button" class="button secondary schedule-studio__period-control" aria-label="Предыдущий период" :disabled="loading||!previousDate" @click="navigate(previousDate,true)">‹</button>
            <strong class="schedule-studio__period-control">{{ singleDay ? labelDate(dateRange.from) : labelDate(dateRange.from)+' — '+labelDate(dateRange.to) }}</strong>
            <button type="button" class="button secondary schedule-studio__period-control" aria-label="Следующий период" :disabled="loading||!nextDate" @click="navigate(nextDate,true)">›</button>
            <button type="button" class="button secondary schedule-studio__period-control" :disabled="loading" @click="navigate(navigation.from,true)">Сегодня</button>
            <label v-if="rentalToolbar&&courtOptions.length>1" class="field-group schedule-studio__court-picker" aria-label="Зал">
                <span class="select-control"><select :value="selectedCourt" :disabled="loading" aria-label="Зал" @change="emit('change-court',$event.target.value)">
                    <option v-for="court in courtOptions" :key="court.id" :value="String(court.id)">{{ court.name }}</option>
                </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
            </label>
            <label class="schedule-studio__date-jump">Дата <input type="date" lang="ru" :min="navigation.from" :max="navigation.to" :value="activeDate||dateRange.from" :disabled="loading" @change="navigate($event.target.value,true)"></label>
            <button v-if="rentalToolbar" type="button" class="button secondary schedule-studio__refresh" aria-label="Обновить расписание" title="Обновить расписание" :disabled="loading" @click="emit('refresh')"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 11a8 8 0 1 0 -2.35 5.65M20 4v7h-7"/></svg></button>
        </nav>
        <div v-if="showVisibilityFilter && mode==='view'" class="schedule-studio__filters" role="group" aria-label="Видимость ячеек">
            <span class="muted schedule-studio__filter-label">Показать</span>
            <div class="schedule-studio__filter-segments"><button v-for="item in filters" :key="item.id" type="button" class="button secondary" :aria-pressed="filter===item.id" @click="toggleFilter(item.id)">{{ item.label }}</button></div>
            <details v-if="rentalToolbar&&showLegend" class="schedule-studio__mobile-legend"><summary aria-label="Обозначения в расписании" title="Обозначения">ⓘ</summary><div class="schedule-studio__legend-popover"><span v-for="id in ['free','busy','request','unknown','closed']" :key="id"><i :data-category="id"></i>{{ labels[id] }}</span></div></details>
            <span v-if="pendingDates.length" class="schedule-studio__pending-caption" role="status">Загружаем остальные даты…</span>
        </div>
        <p v-if="loading" class="schedule-studio__notice" role="status">Загружаем расписание…</p>
        <div v-else-if="errors.size" class="schedule-studio__notice" role="status">Часть расписания не удалось загрузить. <button type="button" class="button secondary" @click="emit('retry')">Повторить</button></div>
        <p v-if="empty" class="schedule-studio__notice" role="status">Нет подходящих интервалов.</p>
        <div class="schedule-studio__body" :class="{'has-selection-info':selectionInfo}">
        <div ref="scroller" class="schedule-studio__scroll mskba-scroll" tabindex="0" aria-label="Таблица расписания" @scroll.passive="onScroll" @keydown="keyboardTraversal">
            <table class="schedule-studio__table" :aria-rowcount="rows.length+(showDayHeaders?2:0)">
                <thead v-if="showDayHeaders">
                    <tr class="schedule-studio__weeks"><th class="schedule-studio__axis">Неделя</th><th v-for="week in weeks" :key="week.start" :colspan="week.dates.length" scope="colgroup">{{ labelDate(week.start) }} — {{ labelDate(week.end) }}</th></tr>
                    <tr class="schedule-studio__days"><th class="schedule-studio__axis">Время</th><th v-for="date in dates" :key="date" scope="col" :data-day-header="date" :class="{'is-active-date':date===activeDate,'is-weekend':[0,6].includes(dayDate(date).getUTCDay()),'is-week-start':dayDate(date).getUTCDay()===1}"><strong>{{ dayDate(date).getUTCDate() }}</strong><small>{{ weekdays.format(dayDate(date)) }}</small></th></tr>
                </thead>
                <tbody>
                    <tr v-if="rowWindow.top" class="schedule-studio__spacer" aria-hidden="true"><td :colspan="dates.length+1" :style="{height:rowWindow.top+'px'}"></td></tr>
                    <tr v-for="(row,index) in renderedCells" :key="row.start" :aria-rowindex="rowWindow.from+index+(showDayHeaders?3:1)" :class="{'is-hour':row.start%60===0}">
                        <th class="schedule-studio__axis" scope="row">{{ clock(row.start) }}</th>
                        <td v-for="cell in row.cells" :key="cell.date" v-memo="[cell,groupHighlighted(cell),selectedKeys.has(cell.date+'|'+cell.row.start),loading,openOccupied,openInquiry,allowExternalClaim,mode,showPrices]" :data-category="cell.category" :data-date="cell.date" :data-start="cell.row.start" :class="{'is-filtered':cell.hidden,'is-joinable':cell.joinable&&!cell.hidden,'is-group-first':cell.first,'is-week-start':cell.weekStart,'is-group-highlighted':groupHighlighted(cell),'is-inherited':cell.inherited,'is-protected':cell.protected,'is-selected':selectedKeys.has(cell.date+'|'+cell.row.start),'has-slot-info':mode==='view'&&!cell.hidden&&infoLines(cell).length>0,'is-price-changed':mode==='view'&&cell.slot?.previousPriceMinor!=null}"  @pointerenter="hoverGroup(cell,$event)" @pointerleave="leaveGroup" @focusin="focusGroup(cell)" @focusout="blurGroup">
                            <button v-if="actionable(cell)" type="button" class="schedule-studio__cell" :aria-label="accessible(cell)" :title="quietUnknown(cell)?accessible(cell):undefined" :aria-pressed="(cell.slot?.selectable||(openInquiry&&cell.slot?.inquiryAllowed)||(allowExternalClaim&&claimable(cell.slot))) ? selectedKeys.has(cell.date+'|'+cell.row.start) : undefined" @click="activate(cell,$event)"><span v-if="quietUnknown(cell)" class="schedule-studio__unknown-mark" aria-hidden="true">?</span><span v-else>{{ cell.title }}</span><small v-if="cell.indicativePrice">Тариф {{ cell.indicativePrice }}</small><small v-if="mode==='edit' && cell.protected">Защищено</small><small v-else-if="cell.category==='request' && showPrices && cell.slot?.priceMinor != null">Уточняется</small><small v-if="mode==='view'&&openInquiry&&cell.slot?.inquiryAllowed&&!cell.slot?.selectable&&!quietUnknown(cell)">Уточнить</small><small v-if="cell.joinable&&cell.first">Присоединиться</small><small v-if="mode==='edit'&&cell.slot?.inquiryCount>0" class="schedule-studio__inquiry-count" :title="'Активных уточнений: '+cell.slot.inquiryCount">{{ cell.slot.inquiryCount }} <span aria-hidden="true">· уточн.</span></small></button>
                            <span v-else class="schedule-studio__cell" :aria-label="accessible(cell)" :title="quietUnknown(cell)?accessible(cell):undefined"><span v-if="quietUnknown(cell)" class="schedule-studio__unknown-mark" aria-hidden="true">?</span><span v-else>{{ cell.title }}</span><small v-if="cell.indicativePrice">Тариф {{ cell.indicativePrice }}</small><small v-if="cell.category==='request' && showPrices && cell.slot?.priceMinor != null">Уточняется</small></span>
                            <PriceChangeInfo v-if="mode==='view'&&showPrices&&cell.slot?.previousPriceMinor!=null&&!cell.hidden" :before="money.format(cell.slot.previousPriceMinor/10**currencyExponent)" :after="money.format(cell.slot.priceMinor/10**currencyExponent)"/>
                            <SlotInfo v-if="mode==='view'&&!cell.hidden&&infoLines(cell).length" :lines="infoLines(cell)"/>
                        </td>
                    </tr>
                    <tr v-if="rowWindow.bottom" class="schedule-studio__spacer" aria-hidden="true"><td :colspan="dates.length+1" :style="{height:rowWindow.bottom+'px'}"></td></tr>
                </tbody>
            </table>
        </div>
        <aside v-if="selectionInfo" class="schedule-studio__selection-info" aria-label="Информация о выбранном интервале">
            <div class="schedule-studio__selection-heading">
                <small class="muted">Выбрано</small>
                <button type="button" class="button secondary schedule-studio__selection-close" aria-label="Снять выделение" @click="emit('clear-selection')"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
            </div>
            <h3 class="schedule-studio__selection-date">{{ selectedDateLabel(selectionInfo.date) }}</h3>
            <div class="schedule-studio__selection-facts">
                <strong>{{ selectionInfo.time }}</strong>
                <span>{{ selectionInfo.duration }} мин</span>
                <span class="muted">{{ selectionInfo.court }}</span>
                <span class="muted">{{ selectionInfo.status }}</span>
            </div>
            <button v-if="selectionInfo.externalClaim" type="button" class="button primary schedule-studio__claim-action" @click="emit('open-external-claim')">Это моя аренда</button>
            <div v-else class="schedule-studio__selection-total" aria-live="polite">
                <small class="muted">Итого</small>
                <div class="schedule-studio__total-value"><strong>{{ selectionInfo.totalMinor===null?'—':money.format(selectionInfo.totalMinor/10**currencyExponent) }}</strong><PriceChangeInfo v-if="selectionInfo.priceChanged&&selectionInfo.previousTotalMinor!=null&&selectionInfo.totalMinor!=null" :before="money.format(selectionInfo.previousTotalMinor/10**currencyExponent)+' (предварительно)'" :after="money.format(selectionInfo.totalMinor/10**currencyExponent)"/></div>
                <small v-if="selectionInfo.priceChanged" class="schedule-studio__sr-only" role="status">Внимание, цена изменилась</small>
                <small v-else-if="selectionInfo.totalAdjusted" class="muted">Итог пересчитан с учётом условий аренды</small>
                <small :class="{'is-price-error':selectionInfo.priceState==='error'}">{{ {estimate:'Предварительная стоимость',checking:'Проверяем цену и доступность…',confirmed:'Стоимость подтверждена',inquiry:'Стоимость требует уточнения',error:'Не удалось подтвердить стоимость'}[selectionInfo.priceState] }}</small>
            </div>
        </aside>
        </div>
        <div v-if="showLegend" class="schedule-studio__legend">
            <span v-for="id in ['free','busy','request','unknown','closed']" :key="id"><i :data-category="id"></i>{{ labels[id] }}</span>
        </div>
    </section>
</template>

<style>
.schedule-studio{--ss-day:118px;--ss-row:36px;--ss-axis:66px;--ss-week:30px;--ss-bg:var(--surface,#fff);--ss-free:color-mix(in srgb,var(--success,#388b50) 13%,var(--ss-bg));--ss-busy:color-mix(in srgb,var(--danger,#dc5660) 16%,var(--ss-bg));--ss-busy-text:var(--danger,#dc5660);--ss-request:color-mix(in srgb,var(--info,#3975b7) 15%,var(--ss-bg));--ss-join-low:color-mix(in srgb,var(--accent,#e86b20) 10%,var(--ss-bg));--ss-join-high:color-mix(in srgb,var(--accent,#e86b20) 31%,var(--ss-bg));min-width:0;color:var(--text);background:var(--ss-bg);border:1px solid var(--line);border-radius:12px;overflow:hidden}
.schedule-studio--compact{--ss-day:104px;--ss-row:32px;--ss-axis:56px}
.schedule-studio__header,.schedule-studio__navigation,.schedule-studio__filters,.schedule-studio__legend{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:10px 12px}
.schedule-studio__header{justify-content:space-between;border-bottom:1px solid var(--line)}
.schedule-studio__header h2,.schedule-studio__header p{margin:0}
.schedule-studio__navigation{border-bottom:1px solid var(--line);font-size:13px}.schedule-studio__navigation .button{min-height:36px;padding:5px 12px}.schedule-studio__date-jump{margin-inline-start:auto;display:flex;align-items:center;gap:6px;color:var(--muted)}.schedule-studio__date-jump input{max-width:145px;background:var(--surface);color:var(--text);border:1px solid var(--line);border-radius:8px;padding:7px}.schedule-studio__days th.is-active-date{box-shadow:inset 0 -3px var(--accent)}.schedule-studio__days th.is-weekend strong{color:var(--danger,#c44747)}
.schedule-studio__filters{border-bottom:1px solid var(--line);font-size:12px}
.schedule-studio__filters .button{min-height:36px;padding:5px 10px;font-size:12px}
.schedule-studio__filters .button[aria-pressed=true]{background:var(--accent);color:var(--on-accent,#14100a);border-color:var(--accent)}
.schedule-studio__scroll{max-height:min(65vh,680px);overflow:auto;overscroll-behavior:contain}
.schedule-studio__table{border-collapse:separate;border-spacing:0;table-layout:fixed;width:max-content;min-width:100%;font-size:12px}
.schedule-studio__table th,.schedule-studio__table td{box-sizing:border-box;border-right:1px solid var(--line);border-bottom:1px solid var(--line);padding:0;text-align:center}
.schedule-studio__table th{font-weight:500;background:var(--ss-bg)}
.schedule-studio__weeks th{position:sticky;top:0;z-index:4;height:var(--ss-week)}
.schedule-studio__days th{position:sticky;top:var(--ss-week);z-index:4;height:49px;min-width:var(--ss-day)}
.schedule-studio__days strong,.schedule-studio__days small{display:block}
.schedule-studio__days strong{font-size:18px}
.schedule-studio__days small{color:var(--muted)}
.schedule-studio__axis{position:sticky;left:0;z-index:3;min-width:var(--ss-axis);width:var(--ss-axis);color:var(--muted)}
.schedule-studio__table thead .schedule-studio__axis{z-index:6;min-width:var(--ss-axis)}
.schedule-studio__table td{width:var(--ss-day);min-width:var(--ss-day);height:var(--ss-row);background:var(--surface-raised,var(--ss-bg));color:var(--text)}
.schedule-studio.is-single-day .schedule-studio__table{width:100%;min-width:100%}
.schedule-studio.is-single-day .schedule-studio__table td{width:auto}
.schedule-studio.is-single-day .schedule-studio__cell{max-width:none}
.schedule-studio [data-category=free]{background:var(--ss-free)}
.schedule-studio [data-category=busy]{background:var(--ss-busy)}
.schedule-studio [data-category=request]{background:var(--ss-request)}
.schedule-studio [data-category=unknown]{background:var(--surface-raised,var(--ss-bg));color:var(--muted)}
.schedule-studio [data-category=closed]{background:var(--field,var(--ss-bg));color:var(--muted)}
.schedule-studio td.is-joinable{animation:scheduleStudioJoin 3.6s ease-in-out infinite}
@keyframes scheduleStudioJoin{0%,100%{background-color:var(--ss-join-low)}50%{background-color:var(--ss-join-high)}}

.schedule-studio td.is-group-highlighted:not(.is-selected){box-shadow:inset 0 0 0 2px color-mix(in srgb,var(--accent,#e86b20) 65%,transparent)}
.schedule-studio__cell{display:flex;flex-direction:column;justify-content:center;align-items:center;width:100%;height:100%;min-height:var(--ss-row);max-width:var(--ss-day);padding:2px 4px;line-height:1.15;background:none;border:0;color:inherit;font:inherit;overflow:hidden}
.schedule-studio__cell span{max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
button.schedule-studio__cell{cursor:pointer}
button.schedule-studio__cell:focus-visible{outline:2px solid var(--accent);outline-offset:-3px}
.schedule-studio__cell small{font-size:10px;font-weight:650}
.schedule-studio__notice{padding:8px 12px;margin:0;color:var(--muted)}
.schedule-studio__legend{font-size:11px;color:var(--muted)}
.schedule-studio__legend span{display:inline-flex;align-items:center;gap:5px}
.schedule-studio__legend i{width:12px;height:12px;border:1px solid var(--line);border-radius:3px}
@media(prefers-reduced-motion:reduce){.schedule-studio td.is-joinable{animation:none;background:var(--ss-join-high)}}
@media(max-width:480px){.schedule-studio{--ss-day:100px;--ss-axis:53px}.schedule-studio__filters .button{min-height:44px}}
.schedule-studio td.is-selected{box-shadow:inset 0 0 0 2px var(--accent);background:color-mix(in srgb,var(--accent) 25%,var(--ss-bg))}.schedule-studio--dialog{display:flex;flex-direction:column;height:100%;min-height:0;--ss-day:126px;--ss-row:37px;--ss-axis:76px}.schedule-studio--dialog .schedule-studio__scroll{flex:1;min-height:0;max-height:none;overflow:auto}.schedule-studio--dialog .schedule-studio__navigation,.schedule-studio--dialog .schedule-studio__filters,.schedule-studio--dialog .schedule-studio__legend{flex:none}.schedule-studio--dialog .schedule-studio__table{min-width:0}.schedule-studio--dialog .schedule-studio__table th,.schedule-studio--dialog .schedule-studio__table td{border-color:var(--line,#e4e6e2)}@media(max-width:640px){.schedule-studio--dialog{--ss-day:104px;--ss-axis:56px;--ss-row:37px}.schedule-studio__date-jump{margin-inline-start:0}}

.schedule-studio--edit td.is-inherited{border:1px dashed var(--muted)}
.schedule-studio--edit td.is-protected{background-image:repeating-linear-gradient(135deg,transparent 0,transparent 8px,color-mix(in srgb,var(--muted) 10%,transparent) 8px,color-mix(in srgb,var(--muted) 10%,transparent) 10px)}
.schedule-studio--edit td.is-selected{outline:2px solid var(--accent);outline-offset:-2px}
.schedule-studio--edit td[data-category=busy].is-selected{background:var(--ss-busy)}

/* The accepted v4.4 geometry and segmented visibility control. The light
   palette follows the prototype; the dark palette keeps portal theme tokens. */
.schedule-studio{--ss-day:126px;--ss-row:37px;--ss-axis:76px;--ss-week:29px;--ss-axis-bg:var(--surface-raised,var(--ss-bg));--ss-week-bg:var(--field,var(--ss-bg));--ss-divider:color-mix(in srgb,var(--muted) 30%,var(--line));--ss-closed-line:color-mix(in srgb,var(--muted) 11%,var(--field,var(--ss-bg)));font-variant-numeric:tabular-nums}
html[data-appearance-mode=light] .schedule-studio{--ss-axis-bg:#fafbf8;--ss-week-bg:#f6f7f4;--ss-free:#f5faf2;--ss-busy:#fbe5e7;--ss-busy-text:#963a44;--ss-request:#e8edf9;--ss-join-low:#fff4e8;--ss-join-high:#ffdbb4;--ss-divider:#cfd3cc;--ss-closed-line:#e9ebe7;--ss-closed-bg:#f3f4f2}
.schedule-studio--compact{--ss-day:104px;--ss-row:32px;--ss-axis:56px}
.schedule-studio__filter-segments{display:flex;flex-wrap:wrap;gap:2px;background:var(--field,var(--surface-raised));padding:3px;border-radius:10px}
.schedule-studio__filters{padding:7px 12px;gap:8px;font-size:11px}
.schedule-studio__filters .schedule-studio__filter-segments .button{border:0!important;box-shadow:none;background:transparent;color:var(--text);min-height:32px;border-radius:8px;font-weight:500;padding:6px 10px}
.schedule-studio__filters .schedule-studio__filter-segments .button[aria-pressed=true]{background:var(--text);color:var(--surface)}
.schedule-studio__weeks th{background:var(--ss-week-bg);font-size:11px;color:var(--muted);height:var(--ss-week)}
.schedule-studio__days th{height:54px;border-bottom:1px solid var(--ss-divider)}
.schedule-studio__days strong,.schedule-studio__days small{display:inline-block;vertical-align:middle}
.schedule-studio__days strong{font-size:22px;font-weight:700;color:var(--text)}
.schedule-studio__days small{margin-inline-start:6px;text-transform:uppercase;font-size:10px;font-weight:400}
.schedule-studio__days th.is-weekend{background:color-mix(in srgb,var(--accent) 4%,var(--ss-bg))}
.schedule-studio__days th.is-weekend strong{color:var(--text)}
.schedule-studio__days th.is-weekend small{color:var(--accent)}
.schedule-studio__table .schedule-studio__axis{background:var(--ss-axis-bg);border-right:1px solid var(--ss-divider);font-weight:400}
.schedule-studio__table .is-week-start{border-left:1px solid var(--ss-divider)}
.schedule-studio__table tr.is-hour td,.schedule-studio__table tr.is-hour th{border-top:1px solid color-mix(in srgb,var(--ss-divider) 45%,transparent)}
.schedule-studio__table td[data-category=closed]{background:repeating-linear-gradient(135deg,var(--ss-closed-bg,var(--field)) 0px,var(--ss-closed-bg,var(--field)) 5px,var(--ss-closed-line) 5px,var(--ss-closed-line) 6px)}
.schedule-studio__table td[data-category=free] .schedule-studio__cell{font-weight:600;color:var(--success)}
html[data-appearance-mode=light] .schedule-studio__table td[data-category=free] .schedule-studio__cell{color:#486944}
.schedule-studio__table td[data-category=busy]:not(.is-joinable) .schedule-studio__cell{color:var(--ss-busy-text)}
html[data-appearance-mode=light] .schedule-studio__table td[data-category=request] .schedule-studio__cell{color:#52629a}
.schedule-studio__cell{white-space:normal;overflow-wrap:anywhere}
.schedule-studio__cell span{white-space:normal;max-width:100%}
.schedule-studio__legend{border-top:1px solid var(--line);padding:7px 12px;gap:9px}
.schedule-studio--compact .schedule-studio__days th{height:42px}
.schedule-studio--compact .schedule-studio__days strong{font-size:18px}
@media(max-width:640px){.schedule-studio{--ss-day:108px;--ss-axis:56px}.schedule-studio__filters .schedule-studio__filter-segments .button{min-height:40px;padding:5px 8px;font-size:11px}.schedule-studio__days strong{font-size:20px}.schedule-studio__days th{height:44px}.schedule-studio__legend{gap:6px;font-size:10px}.schedule-studio__navigation{padding:7px 10px}.schedule-studio__navigation .button{min-height:40px}.schedule-studio__cell{font-size:11px}}

/* Keep cell borders and axes intact when narrowing the visibility filter. */
.schedule-studio__table td.is-filtered{background:var(--ss-bg)!important;animation:none;box-shadow:none}
.schedule-studio__table td.is-filtered .schedule-studio__cell{opacity:.17}
.schedule-studio__unknown-mark{display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;border:1px solid currentColor;border-radius:50%;font-size:13px;font-weight:600;line-height:1;opacity:.29;color:var(--muted)}
button.schedule-studio__cell:hover .schedule-studio__unknown-mark,button.schedule-studio__cell:focus-visible .schedule-studio__unknown-mark,.is-selected .schedule-studio__unknown-mark{opacity:.9;color:var(--accent)}
.schedule-studio .schedule-studio__filters .schedule-studio__filter-segments button.button[aria-pressed=true]:is(:hover,:focus-visible,:active),.schedule-studio .schedule-studio__filters .schedule-studio__filter-segments button.button[aria-pressed=true]{background:var(--text)!important;color:var(--surface)!important;border-color:transparent!important;transition:none!important}

/* Fixed geometry only for virtual rows; skip hundreds of offscreen nodes. */
.schedule-studio.is-virtualized .schedule-studio__scroll{overflow-anchor:none}
.schedule-studio.is-virtualized .schedule-studio__table tbody tr:not(.schedule-studio__spacer){height:var(--ss-row)}
.schedule-studio.is-virtualized .schedule-studio__table tbody td:not([colspan]) .schedule-studio__cell{height:calc(var(--ss-row) - 1px);min-height:0;box-sizing:border-box}
.schedule-studio.is-virtualized .schedule-studio__table .schedule-studio__spacer td{padding:0;border:0;min-width:0;background:transparent}
.schedule-studio.is-virtualized td.is-joinable{animation:none;background:var(--ss-join-high)}

/* Context belongs to the table shell, not the dialog's action footer. */
.schedule-studio__body{position:relative;min-width:0;min-height:0;display:flex;overflow:hidden}
.schedule-studio__body>.schedule-studio__scroll{min-width:0;flex:1}
.schedule-studio--dialog>.schedule-studio__body{flex:1;min-height:0}
.schedule-studio__selection-info{position:absolute;inset:0 auto 0 0;width:min(320px,80%);box-sizing:border-box;z-index:8;background:var(--ss-bg);border-right:1px solid var(--line);overflow:auto;padding:16px;box-shadow:8px 0 20px #0001;animation:studio-drawer-enter .18s ease-out}
.schedule-studio__pending-caption{margin-inline-start:auto;color:var(--muted);font-size:11px}
.schedule-studio__selection-heading{display:flex;justify-content:space-between;align-items:center;gap:8px}
.schedule-studio__selection-date{margin:4px 0 14px;font-size:16px;white-space:nowrap}
.schedule-studio__selection-heading .schedule-studio__selection-close{display:inline-flex;align-items:center;justify-content:center;flex:0 0 44px;width:44px;height:44px;min-width:44px;min-height:44px;max-width:44px;max-height:44px;box-sizing:border-box;padding:0;margin:0}
.schedule-studio__selection-facts{display:grid;gap:7px;padding:12px;border:1px solid var(--line);border-radius:8px;background:var(--surface-raised,var(--ss-bg));font-size:13px}
.schedule-studio__body.has-selection-info>.schedule-studio__scroll{margin-inline-start:min(320px,80%)}
@keyframes studio-drawer-enter{from{transform:translateX(-100%)}to{transform:translateX(0)}}
@media(max-width:640px){.schedule-studio__selection-info{width:clamp(150px,44%,220px);padding:10px}.schedule-studio__body.has-selection-info>.schedule-studio__scroll{margin-inline-start:clamp(150px,44%,220px)}.schedule-studio__selection-date{font-size:13px}.schedule-studio__selection-facts{padding:8px;font-size:12px}}
@media(prefers-reduced-motion:reduce){.schedule-studio__selection-info{animation:none}}

.schedule-studio__selection-total{display:grid;gap:4px;margin-top:12px;padding:12px 0;border-top:1px solid var(--line);font-variant-numeric:tabular-nums}
.schedule-studio__selection-total strong{font-size:clamp(18px,2vw,25px);line-height:1.2;color:var(--text);overflow-wrap:anywhere}
.schedule-studio__selection-total small{font-size:11px;color:var(--muted)}
.schedule-studio__selection-total .is-price-error{color:var(--danger,#b42318)}
.schedule-studio td.is-price-changed{position:relative}
.schedule-studio td.is-price-changed .schedule-studio__cell{padding-inline-end:25px}
.schedule-studio td.is-price-changed>.schedule-price-info{position:absolute;inset-inline-end:2px;top:50%;transform:translateY(-50%)}
.schedule-studio__total-value{display:flex;align-items:center;gap:4px}
.schedule-studio__sr-only{position:absolute;width:1px;height:1px;padding:0;overflow:hidden;clip-path:inset(50%);white-space:nowrap}

.schedule-studio__mobile-legend{display:none}
.schedule-studio__court-picker{min-width:0;width:auto;max-width:260px;flex:0 1 240px;margin-inline-start:auto}
.schedule-studio__court-picker .select-control{display:block;width:100%}
.schedule-studio__court-picker select{width:100%;min-width:0;height:44px;min-height:44px;box-sizing:border-box;padding-block:6px;padding-inline-start:10px;font-size:16px;line-height:24px;text-overflow:ellipsis;white-space:nowrap}
.has-rental-toolbar .schedule-studio__date-jump{margin-inline-start:auto}
.has-rental-toolbar .schedule-studio__court-picker+.schedule-studio__date-jump{margin-inline-start:0}
.has-rental-toolbar .schedule-studio__date-jump input{height:44px;min-height:44px;box-sizing:border-box;width:164px;max-width:none;min-width:0;font-size:16px;line-height:24px;white-space:nowrap;padding-inline:8px}
.has-rental-toolbar .schedule-studio__date-jump input::-webkit-date-and-time-value{white-space:nowrap;text-align:start;min-width:0}
.has-rental-toolbar .schedule-studio__refresh{display:inline-flex;justify-content:center;align-items:center;flex:0 0 44px;box-sizing:border-box;width:44px;height:44px;min-width:44px;min-height:44px;padding:0}
@media(max-width:640px){
    .has-rental-toolbar .schedule-studio__period-control,.has-rental-toolbar .schedule-studio__filter-label,.has-rental-toolbar .schedule-studio__legend{display:none}
    .has-rental-toolbar .schedule-studio__navigation{display:flex;flex-wrap:nowrap;gap:6px;padding:6px 8px}
    .has-rental-toolbar .schedule-studio__court-picker{flex:1 1 0;max-width:none;margin-inline-start:0}
    .has-rental-toolbar .schedule-studio__court-picker select{font-size:16px;padding-inline-start:8px;padding-inline-end:28px}
    .has-rental-toolbar .schedule-studio__court-picker .select-control>svg{inset-inline-end:8px;width:16px;height:16px}
    .has-rental-toolbar .schedule-studio__date-jump{margin:0;gap:0;flex:none;font-size:0}
    .has-rental-toolbar .schedule-studio__date-jump input{width:164px;font-size:16px;box-sizing:border-box}
    .has-rental-toolbar .schedule-studio__filters{gap:4px;padding:4px 8px;position:relative;flex-wrap:nowrap}
    .has-rental-toolbar .schedule-studio__filter-segments{flex-wrap:nowrap;overflow-x:auto;min-width:0;flex:1}
    .has-rental-toolbar .schedule-studio__filter-segments button{white-space:nowrap;flex:none}
    .has-rental-toolbar .schedule-studio__pending-caption{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}
    .schedule-studio__mobile-legend{display:block;flex:none}
    .schedule-studio__mobile-legend summary{cursor:pointer;list-style:none;padding:8px;line-height:1;font-size:18px}
    .schedule-studio__mobile-legend summary::-webkit-details-marker{display:none}
    .schedule-studio__legend-popover{position:absolute;z-index:15;right:8px;top:100%;display:grid;gap:6px;padding:10px;background:var(--surface);border:1px solid var(--line);border-radius:8px;box-shadow:0 4px 16px #0002}
    .schedule-studio__legend-popover span{display:flex;gap:6px;align-items:center;font-size:12px}
    .schedule-studio__legend-popover i{width:12px;height:12px;border:1px solid var(--line);border-radius:3px}
}
.schedule-studio__claim-action{width:100%;white-space:normal;min-height:44px;margin-block-start:12px}
.schedule-studio td.has-slot-info .schedule-studio__cell{padding-inline-end:25px}
.schedule-studio td.has-slot-info>.schedule-slot-info{position:absolute;inset-inline-end:2px;top:50%;transform:translateY(-50%)}
</style>
