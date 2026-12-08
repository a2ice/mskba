<script setup>
import { computed, ref, watch } from 'vue';
import { scheduleDates, scheduleRows, weekColumns } from './calendar.js';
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
    openInquiry: {type: Boolean, default: false},
    showDayHeaders: {type: Boolean, default: true},
    mode: {type: String, default: 'view'},
    priceScope: {type: String, default: 'whole'},
    managementField: {type: String, default: 'price'},
    currency: {type: String, default: 'RUB'},
    currencyExponent: {type: Number, default: 2},
});
const emit = defineEmits(['select-slot','open-event','retry']);
const filters = computed(()=>[{id:'all',label:'Все'},{id:'free',label:'Свободные'},{id:'busy',label:'Занятые'},{id:'join',label:'Присоединиться'},...(props.openInquiry?[{id:'clarify',label:'Уточнить'}]:[])]);
const filter = ref('all');
const hoveredGroup = ref(null);
const focusedGroup = ref(null);
watch([filter, () => props.days, () => props.loading], () => { hoveredGroup.value = null; focusedGroup.value = null; });
watch(() => props.showVisibilityFilter, shown => {if (!shown) filter.value = 'all';});
const dates = computed(() => scheduleDates(props.dateRange, props.mode==='edit'?31:9));
const weeks = computed(() => weekColumns(dates.value));
const rows = computed(() => scheduleRows(props.step, props.timeRange));
const clock = value => String(Math.floor(value/60)).padStart(2,'0')+':'+String(value%60).padStart(2,'0');
const formatter = new Intl.DateTimeFormat('ru-RU',{day:'numeric',month:'short',timeZone:'UTC'});
const weekdays = new Intl.DateTimeFormat('ru-RU',{weekday:'short',timeZone:'UTC'});
const dayDate = date => new Date(date+'T00:00:00Z');
const labelDate = date => formatter.format(dayDate(date));
const money = computed(()=>new Intl.NumberFormat('ru-RU',{style:'currency',currency:props.currency,maximumFractionDigits:props.currencyExponent}));
const selectedKeys=computed(()=>new Set(props.selectedStarts));
const labels = {free:'Свободно',busy:'Занято',request:'Уточняется',unknown:'Не определено',closed:'Недоступно'};
const cells = computed(() => rows.value.map(row => ({...row, cells:dates.value.map(date => {
    const slot = cellAt(props.days.get(date),row);
    const previous = props.days.get(date)?.slots.get(row.start-props.step);
    const first = !slot?.groupKey || slot.groupKey !== previous?.groupKey || row.start === rows.value[0]?.start;
    const category = cellCategory(slot);
    const joinable = props.mode==='view'&&isJoinable(slot);
    const event = slot?.event;
    const indicativePrice = props.mode==='view'&&props.showKnownUnknownPrices&&props.showPrices&&category==='unknown'&&slot?.stale===false&&slot.priceMinor!=null ? money.value.format(slot.priceMinor/100) : null;
    const amount=props.mode==='edit'?slot?.tariffs?.[props.priceScope]?.minor:slot?.priceMinor;
    const title = props.mode==='edit' && props.managementField==='hours' && slot ? (slot.hoursOpen===null?'Не задан':slot.hoursOpen?'Открыт':'Закрыт') : props.mode==='edit' && props.showPrices && amount!=null ? money.value.format(amount/10**props.currencyExponent) : event && first ? event.title
        : ['free','request'].includes(category) && props.showPrices && slot?.priceMinor != null ? money.value.format(slot.priceMinor/100)
        : slot?.groupKey && !first ? '' : labels[category];
    return {date,row,slot,category,first,joinable,title,indicativePrice,inherited:props.mode==='edit' && props.managementField!=='occupancy' && slot?.courtContext && (props.managementField==='hours' ? slot?.hoursLevel==='venue' : slot?.tariffs?.[props.priceScope]?.level==='venue'),protected:props.mode==='edit'&&slot?.protected,hidden:props.mode==='view'&&!matchesVisibility(slot,filter.value)};
})})));
const empty = computed(() => !props.loading && cells.value.every(row=>row.cells.every(cell=>cell.hidden)));
function activate(cell,event) {
    if(cell.hidden || props.loading || !cell.slot)return;
    if(props.mode==='edit'){emit('select-slot',cell.slot,{extend:event?.shiftKey===true});return;}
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
function actionable(cell) {return Boolean(!cell.hidden&&!props.loading&&((props.mode==='edit'&&cell.slot)||cell.slot?.event||cell.slot?.selectable||(props.openInquiry&&cell.slot?.inquiryAllowed)||(props.openOccupied&&cell.category==='busy')));}
function accessible(cell) {return [labelDate(cell.date),clock(cell.row.start)+'–'+clock(cell.row.end),cell.slot?.event?.title||labels[cell.category],cell.indicativePrice?'Тариф '+cell.indicativePrice:'',cell.joinable?'Можно присоединиться':'',props.mode==='edit'&&cell.slot?.inquiryCount>0?'Активных уточнений: '+cell.slot.inquiryCount:''].filter(Boolean).join(', ');}
</script>

<template>
    <section class="schedule-studio" :class="['schedule-studio--'+layout,'schedule-studio--'+mode]" :aria-busy="loading">
        <header v-if="showHeader" class="schedule-studio__header">
            <div><h2>Расписание</h2><p v-if="venueName || courtName" class="muted">{{ [venueName,courtName].filter(Boolean).join(' · ') }}</p></div>
            <span class="muted">{{ step }} мин</span>
        </header>
        <div v-if="showVisibilityFilter && mode==='view'" class="schedule-studio__filters" role="group" aria-label="Видимость ячеек">
            <span class="muted">Показать</span>
            <button v-for="item in filters" :key="item.id" type="button" class="button secondary" :aria-pressed="filter===item.id" @click="filter=item.id">{{ item.label }}</button>
        </div>
        <p v-if="loading" class="schedule-studio__notice" role="status">Загружаем расписание…</p>
        <div v-else-if="errors.size" class="schedule-studio__notice" role="status">Часть расписания не удалось загрузить. <button type="button" class="button secondary" @click="emit('retry')">Повторить</button></div>
        <p v-if="empty" class="schedule-studio__notice" role="status">Нет подходящих интервалов.</p>
        <div class="schedule-studio__scroll mskba-scroll" tabindex="0" aria-label="Таблица расписания">
            <table class="schedule-studio__table">
                <thead v-if="showDayHeaders">
                    <tr class="schedule-studio__weeks"><th class="schedule-studio__axis">Неделя</th><th v-for="week in weeks" :key="week.start" :colspan="week.dates.length" scope="colgroup">{{ labelDate(week.start) }} — {{ labelDate(week.end) }}</th></tr>
                    <tr class="schedule-studio__days"><th class="schedule-studio__axis">Время</th><th v-for="date in dates" :key="date" scope="col"><strong>{{ dayDate(date).getUTCDate() }}</strong><small>{{ weekdays.format(dayDate(date)) }}</small></th></tr>
                </thead>
                <tbody>
                    <tr v-for="row in cells" :key="row.start">
                        <th class="schedule-studio__axis" scope="row">{{ clock(row.start) }}</th>
                        <td v-for="cell in row.cells" :key="cell.date" :data-category="cell.category" :data-date="cell.date" :data-start="cell.row.start" :class="{'is-hidden':cell.hidden,'is-joinable':cell.joinable,'is-group-first':cell.first,'is-group-highlighted':groupHighlighted(cell),'is-inherited':cell.inherited,'is-protected':cell.protected,'is-selected':selectedKeys.has(cell.date+'|'+cell.row.start)}" :aria-hidden="cell.hidden || undefined" @pointerenter="hoverGroup(cell,$event)" @pointerleave="leaveGroup" @focusin="focusGroup(cell)" @focusout="blurGroup">
                            <button v-if="actionable(cell)" type="button" class="schedule-studio__cell" :aria-label="accessible(cell)" :aria-pressed="(cell.slot?.selectable||(openInquiry&&cell.slot?.inquiryAllowed)) ? selectedKeys.has(cell.date+'|'+cell.row.start) : undefined" @click="activate(cell,$event)"><span>{{ cell.title }}</span><small v-if="mode==='edit' && cell.protected">Защищено</small><small v-else-if="cell.category==='request' && showPrices && cell.slot?.priceMinor != null">Уточняется</small><small v-if="mode==='view'&&openInquiry&&cell.slot?.inquiryAllowed&&!cell.slot?.selectable">Уточнить</small><small v-if="cell.joinable&&cell.first">Присоединиться</small><small v-if="mode==='edit'&&cell.slot?.inquiryCount>0" class="schedule-studio__inquiry-count" :title="'Активных уточнений: '+cell.slot.inquiryCount">{{ cell.slot.inquiryCount }} <span aria-hidden="true">· уточн.</span></small></button>
                            <span v-else class="schedule-studio__cell" :aria-label="accessible(cell)">{{ cell.title }}<small v-if="cell.indicativePrice">Тариф {{ cell.indicativePrice }}</small><small v-if="cell.category==='request' && showPrices && cell.slot?.priceMinor != null">Уточняется</small></span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div v-if="showLegend" class="schedule-studio__legend">
            <span v-for="id in ['free','busy','request','unknown','closed']" :key="id"><i :data-category="id"></i>{{ labels[id] }}</span>
        </div>
    </section>
</template>

<style>
.schedule-studio{--ss-day:118px;--ss-row:36px;--ss-axis:66px;--ss-week:30px;--ss-bg:var(--surface,#fff);--ss-free:color-mix(in srgb,var(--success,#388b50) 13%,var(--ss-bg));--ss-busy:color-mix(in srgb,var(--accent,#e86b20) 15%,var(--ss-bg));--ss-request:color-mix(in srgb,var(--info,#3975b7) 15%,var(--ss-bg));--ss-join-low:color-mix(in srgb,var(--accent,#e86b20) 10%,var(--ss-bg));--ss-join-high:color-mix(in srgb,var(--accent,#e86b20) 31%,var(--ss-bg));min-width:0;color:var(--text);background:var(--ss-bg);border:1px solid var(--line);border-radius:12px;overflow:hidden}
.schedule-studio--compact{--ss-day:104px;--ss-row:32px;--ss-axis:56px}
.schedule-studio__header,.schedule-studio__filters,.schedule-studio__legend{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:10px 12px}
.schedule-studio__header{justify-content:space-between;border-bottom:1px solid var(--line)}
.schedule-studio__header h2,.schedule-studio__header p{margin:0}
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
.schedule-studio [data-category=free]{background:var(--ss-free)}
.schedule-studio [data-category=busy]{background:var(--ss-busy)}
.schedule-studio [data-category=request]{background:var(--ss-request)}
.schedule-studio [data-category=unknown]{background:var(--surface-raised,var(--ss-bg));color:var(--muted)}
.schedule-studio [data-category=closed]{background:var(--field,var(--ss-bg));color:var(--muted)}
.schedule-studio td.is-joinable{animation:scheduleStudioJoin 3.6s ease-in-out infinite}
@keyframes scheduleStudioJoin{0%,100%{background-color:var(--ss-join-low)}50%{background-color:var(--ss-join-high)}}
.schedule-studio td.is-hidden{visibility:hidden;pointer-events:none;animation:none}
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
.schedule-studio td.is-selected{box-shadow:inset 0 0 0 2px var(--accent);background:color-mix(in srgb,var(--accent) 25%,var(--ss-bg))}.schedule-studio--day .schedule-studio__scroll{max-height:none;overflow:visible}.schedule-studio--day .schedule-studio__table{width:100%;min-width:100%}.schedule-studio--day .schedule-studio__table td{width:auto;max-width:none}.schedule-studio--day .schedule-studio__cell{max-width:none;min-height:44px}.schedule-studio--day{--ss-row:44px}.schedule-studio--day .schedule-studio__axis{width:72px;min-width:72px}.schedule-studio--day .schedule-studio__table th{position:static}

.schedule-studio--edit td.is-inherited{border:1px dashed var(--muted)}
.schedule-studio--edit td.is-protected{background-image:repeating-linear-gradient(135deg,transparent 0,transparent 8px,color-mix(in srgb,var(--muted) 10%,transparent) 8px,color-mix(in srgb,var(--muted) 10%,transparent) 10px)}
.schedule-studio--edit td.is-selected{outline:2px solid var(--accent);outline-offset:-2px}
</style>
