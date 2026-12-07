<script setup>
import {computed,ref,shallowRef,onMounted,onBeforeUnmount,nextTick} from 'vue';
import ScheduleStudio from './ScheduleStudio.vue';
import ScheduleRequestsPanel from './ScheduleRequestsPanel.vue';
import ExternalRentalPanel from './ExternalRentalPanel.vue';
import IntegrationPreviewPanel from './IntegrationPreviewPanel.vue';
import {scheduleDates} from './calendar.js';
import {resolveScheduleFocus} from './context-focus.js';
import {projectManagement,planManagementSelection,slotKey} from './management-projection.js';

const props=defineProps({endpoint:String,tariffEndpoint:String,hoursEndpoint:String,occupancyEndpoint:String,requestsEndpoint:String,externalRentalsEndpoint:String,renterSearchEndpoint:String,integrationEndpoint:String,integrationApplyEndpoint:String,csrf:String,venueId:String,venueName:String,targets:Array,today:String,initialField:String,autoLoad:Boolean,initialFocus:Object});
const courtId=ref(props.initialFocus?.courtId??props.targets[0]?.id??'');
const from=ref(props.today),to=ref(props.today);
const model=shallowRef(null),loading=ref(false),error=ref('');
const selection=ref(null),anchor=ref(null),scope=ref('slot'),effect=ref('week'),priceScope=ref('whole');
const active=ref(null),timeRange={from:'00:00',to:'24:00'};
const panel=ref(null),gridShell=ref(null);
const draftAction=ref(['hours','price','occupancy'].includes(props.initialField)?props.initialField:'price'),draftPrice=ref(''),draftAvailability=ref('closed'),draftOccupancy=ref('unknown'),priceOperation=ref('set');
const applying=ref(false),confirming=ref(false),notice=ref('');
const drawerTab=ref('parameters'),requestsLocked=ref(false);
const externalEnabled=computed(()=>!!props.externalRentalsEndpoint&&!!courtId.value&&model.value?.externalRecordsAllowed===true);
const externalCreateAllowed=computed(()=>selection.value?.fromDay===selection.value?.toDay&&scope.value==='slot');
const integrationEnabled=computed(()=>!!props.integrationEndpoint&&model.value?.integration?.previewAllowed===true);
const blocked=computed(()=>applying.value||requestsLocked.value);
const requestInterval=computed(()=>active.value?{
    venueId:props.venueId,courtId:courtId.value||null,date:active.value.date,
    start:selection.value&&selection.value.fromDay===selection.value.toDay?selection.value.start:active.value.start,
    end:selection.value&&selection.value.fromDay===selection.value.toDay?selection.value.end:active.value.end,
}:null);
const requestKey=computed(()=>JSON.stringify(requestInterval.value));
let drawerScroll=null;
const target=computed(()=>props.targets.find(item=>String(item.id)===String(courtId.value)));
const plan=computed(()=>planManagementSelection(model.value,timeRange,selection.value,scope.value,effect.value,draftAction.value,draftAction.value==='occupancy'?draftOccupancy.value:draftAvailability.value));
const selectedStarts=computed(()=>plan.value.selected.map(slotKey));
const clock=minute=>String(Math.floor(minute/60)).padStart(2,'0')+':'+String(minute%60).padStart(2,'0');
const levelLabel={venue:'Площадка',court:'Зал',mixed:'Зал + ограничения площадки'};
const sourceLabel={manual:'Ручная корректировка',configured:'Настроенное правило',unknown:'Не определён'};
const ruleLabel={manual_date:'Ручная цена на дату',manual_weekly:'Ручная недельная цена',court_calendar:'Календарная цена зала',court_weekly:'Недельная цена зала',court_base:'Базовая цена зала',venue_calendar:'Цена площадки на дату',venue_weekly:'Недельная цена площадки',venue_base:'Базовая цена площадки',venue_mixed:'Несколько правил площадки'};
const protectionLabel={booking:'Действующая аренда или заявка',external:'Внешние данные недоступны или защищены'};
const externalLabel={available:'Свободно по снимку',booked:'Занято по снимку',unavailable:'Недоступно',unknown:'Неизвестно'};
const scopeOptions=[['slot','Выбранные ячейки'],['column','Весь день'],['weekday','Такой день недели'],['workday','Будни'],['weekend','Выходные'],['week','Вся неделя']];
const occupancyLabels={available:'Свободно',booked:'Занято',unknown:'Не определено'};
const occupancySources={manual:'Ручной ввод',integration:'Интеграция',unknown:'Не подтверждено'};
const actionOptions=computed(()=>[
    ...(model.value?.permissions.prices?[['price','Стоимость']]:[]),
    ...(model.value?.permissions.hours?[['hours','График работы']]:[]),
    ...(model.value?.permissions.occupancy&&props.occupancyEndpoint?[['occupancy','Занятость']]:[]),
]);
const activeTariff=computed(()=>active.value?.tariffs?.[priceScope.value]??null);
const formatMinor=minor=>model.value?.currency&&minor!=null?new Intl.NumberFormat('ru-RU',{style:'currency',currency:model.value.currency,maximumFractionDigits:model.value.exponent}).format(minor/10**model.value.exponent):'—';
let controller=null;
function resetSelection(){drawerTab.value='parameters';requestsLocked.value=false;confirming.value=false;drawerScroll=null;selection.value=null;anchor.value=null;active.value=null;scope.value='slot';effect.value='week';}
function defaultRange(){
    const day=new Date(props.today+'T00:00:00Z');day.setUTCDate(day.getUTCDate()+6);
    to.value=day.toISOString().slice(0,10);
}
defaultRange();
function dateChanged(){controller?.abort();notice.value='';model.value=null;loading.value=false;error.value='';resetSelection();}
async function load({keepNotice=false,keepSelection=false}={}){
    if(!keepNotice)notice.value='';
    controller?.abort();const request=new AbortController();controller=request;
    loading.value=true;if(!keepSelection){model.value=null;resetSelection();}error.value='';
    const expected={venueId:props.venueId,courtId:courtId.value||null,from:from.value,to:to.value};
    try{
        scheduleDates(expected,31);
        const url=new URL(props.endpoint,location.href);
        if(url.origin!==location.origin)throw new Error('Некорректный адрес расписания');
        if(expected.courtId)url.searchParams.set('court_id',expected.courtId);
        url.searchParams.set('from',expected.from);url.searchParams.set('to',expected.to);
        const response=await fetch(url,{signal:request.signal,credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
        const data=await response.json();
        if(!response.ok)throw new Error(data.message||'Не удалось загрузить расписание');
        const result=projectManagement(data,expected);
        if(!request.signal.aborted){
            if(keepSelection&&model.value?.step===result.step&&active.value){
                active.value=result.days.get(active.value.date)?.slots.get(active.value.start)||null;
                confirming.value=false;
            }else if(keepSelection){resetSelection();}
            model.value=result;if(!actionOptions.value.some(([key])=>key===draftAction.value))draftAction.value=actionOptions.value[0]?.[0]||'occupancy';
        }
    }catch(e){if(!request.signal.aborted){model.value=null;resetSelection();error.value=e instanceof RangeError?'Выберите корректный период до 31 дня.':e.message;}}
    finally{if(!request.signal.aborted)loading.value=false;}
}
async function selectSlot(slot,{extend=false}={}){
    if(blocked.value||loading.value)return;
    const sc=gridShell.value?.querySelector('.schedule-studio__scroll');
    if(!active.value&&sc)drawerScroll={left:sc.scrollLeft,top:sc.scrollTop};
    confirming.value=false;
    const first=extend&&anchor.value?anchor.value:slot;
    if(!extend||!anchor.value)anchor.value=slot;
    active.value=slot;scope.value='slot';effect.value='week';
    if(props.requestsEndpoint&&(slot.protection==='booking'||!actionOptions.value.length))drawerTab.value='requests';
    else if((drawerTab.value==='integration'&&!integrationEnabled.value)||(drawerTab.value==='external'&&!externalEnabled.value))drawerTab.value='parameters';
    selection.value={day:slot.date,fromDay:[first.date,slot.date].sort()[0],toDay:[first.date,slot.date].sort()[1],
        start:Math.min(first.start,slot.start),end:Math.max(first.end,slot.end)};
    draftPrice.value='';
    await nextTick();
    const cell=gridShell.value?.querySelector('[data-date="'+slot.date+'"][data-start="'+slot.start+'"]');
    if(cell&&sc){const c=cell.getBoundingClientRect(),r=sc.getBoundingClientRect();if(c.right>r.right)sc.scrollLeft+=c.right-r.right;else if(c.left<r.left+60)sc.scrollLeft+=c.left-r.left-60;}
}
function setScope(value){scope.value=value;confirming.value=false;}
async function closeSelection(){if(blocked.value)return;const saved=drawerScroll;resetSelection();await nextTick();const sc=gridShell.value?.querySelector('.schedule-studio__scroll');if(sc&&saved){sc.scrollLeft=saved.left;sc.scrollTop=saved.top;}}
const canApply=computed(()=>plan.value.eligible.length>0 && plan.value.selected.length<=2000 &&
    (draftAction.value==='occupancy'?model.value?.permissions.occupancy&&!!props.occupancyEndpoint:draftAction.value==='hours' ? model.value?.permissions.hours : model.value?.permissions.prices &&
        (priceOperation.value==='clear'||/^\d+(?:[.,]\d{1,3})?$/.test(draftPrice.value.trim()))));
async function applyChanges(){
    if(!canApply.value||blocked.value||!confirming.value)return;
    const current=model.value, slots=plan.value.selected.map(({date,start})=>({date,start}));
    applying.value=true;error.value='';notice.value='';
    try{
        const hours=draftAction.value==='hours',occupancy=draftAction.value==='occupancy';
        const url=new URL(occupancy?props.occupancyEndpoint:hours?props.hoursEndpoint:props.tariffEndpoint,location.href);if(url.origin!==location.origin)throw new Error('Некорректный адрес сохранения');
        const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',
            headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':props.csrf},
            body:JSON.stringify({court_id:courtId.value||null,from:current.dates[0],to:current.dates.at(-1),version:current.version,slots,
                ...(occupancy?{operation:draftOccupancy.value}:hours?{operation:draftAvailability.value}:{scope:priceScope.value,operation:priceOperation.value,amount:priceOperation.value==='clear'?null:draftPrice.value.trim()})})});
        const data=await response.json();
        if(!response.ok)throw new Error(Object.values(data.errors||{}).flat()[0]||data.message||'Не удалось сохранить параметры');
        notice.value='Сохранено: '+data.changed+' · защищённых пропущено: '+data.skipped;
        await load({keepNotice:true,keepSelection:true});
    }catch(e){error.value=e.message;confirming.value=false;}
    finally{applying.value=false;}
}
function refreshAfterBooking(){void load({keepNotice:true,keepSelection:true});}
onMounted(async()=>{
    const focus=props.initialFocus;
    if(!focus){if(props.autoLoad)void load();return;}
    from.value=to.value=focus.date;
    await load();
    if(controller?.signal.aborted||courtId.value!==focus.courtId||from.value!==focus.date||to.value!==focus.date||!model.value)return;
    const match=resolveScheduleFocus(model.value,focus);
    if(!match){notice.value='Исходный интервал не совпадает с текущим шагом расписания. Выберите время вручную.';return;}
    await selectSlot(match.first);
    if(!active.value||courtId.value!==focus.courtId||from.value!==focus.date||to.value!==focus.date)return;
    selection.value=match.selection;
    if(props.requestsEndpoint)drawerTab.value='requests';
    await nextTick();
    gridShell.value?.querySelector('[data-date="'+focus.date+'"][data-start="'+focus.start+'"]')?.scrollIntoView({block:'nearest',inline:'nearest'});
});
onBeforeUnmount(()=>controller?.abort());
</script>

<template>
    <section class="panel app-venue-editor__panel management-studio">
        <h2>Schedule Studio · управление расписанием</h2>
        <p class="muted">Рабочая сетка. Период до 31 дня; тарифы за один шаг без комиссий и индивидуальных скидок.</p>
        <form class="management-studio__controls" @submit.prevent="load">
            <label>Площадка / зал<select v-model="courtId" :disabled="blocked" @change="dateChanged"><option v-for="item in targets" :key="item.id" :value="item.id">{{ item.label }}</option></select></label>
            <label>Начало<input v-model="from" :disabled="blocked" type="date" required @change="dateChanged"></label>
            <label>Конец<input v-model="to" :disabled="blocked" type="date" required @change="dateChanged"></label>
            <button type="submit" class="button primary" :disabled="loading||blocked">{{ loading?'Загрузка…':'Показать расписание' }}</button>
        </form>
        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" class="management-studio__error" role="alert">{{ error }}</p>
        <template v-if="model">
            <div class="management-studio__meta">
                <span>Шаг: {{ model.step }} мин</span><span>{{ model.timezone }}</span>
                <span v-if="model.minimum">Минимум {{ model.minimum }} мин</span>
                <span v-if="model.maximum">Максимум {{ model.maximum }} мин</span>
                <label v-if="actionOptions.length>1">Параметр<select v-model="draftAction" :disabled="blocked" @change="confirming=false"><option v-for="[key,label] in actionOptions" :key="key" :value="key">{{ label }}</option></select></label>
                <label v-if="model.permissions.prices&&draftAction==='price'">Тариф<select v-model="priceScope" :disabled="blocked" @change="confirming=false"><option value="whole">Весь зал</option><option value="half">Половина</option></select></label>
            </div>
            <p class="muted" v-if="!courtId">Уровень площадки: общие правила, а не доступность каждого зала. Заявки любого зала защищены.</p>
            <p class="muted" v-if="model.sharedHoursProtected">Общие часы площадки защищены: один или несколько залов используют внешний источник. Выберите конкретный зал.</p>
            <p class="muted" v-if="model.integration">Интеграция: {{ model.integration.provider }} · {{ model.integration.from }} — {{ model.integration.to }} · обновлено {{ new Date(model.integration.observedAt).toLocaleString('ru-RU',{timeZone:model.timezone}) }}<span v-if="model.integration.stale"> · исходный снимок устарел</span></p>
            <div class="management-studio__workspace" :class="{'has-selection':active}">
                <aside v-if="active" ref="panel" class="management-studio__drawer">
                    <div class="management-studio__drawer-heading"><strong>Параметры интервала</strong><button class="button secondary" type="button" aria-label="Закрыть параметры" :disabled="blocked" @click="closeSelection">×</button></div>
                    <div v-if="requestsEndpoint||integrationEnabled||externalEnabled" class="management-studio__tabs">
                        <button type="button" class="button secondary" :aria-pressed="drawerTab==='parameters'" :disabled="blocked" @click="drawerTab='parameters'">Параметры</button>
                        <button v-if="requestsEndpoint" type="button" class="button secondary" :aria-pressed="drawerTab==='requests'" :disabled="blocked" @click="drawerTab='requests'">Заявки</button>
                        <button v-if="externalEnabled" type="button" class="button secondary" :aria-pressed="drawerTab==='external'" :disabled="blocked" @click="drawerTab='external'">Внешние аренды</button>
                        <button v-if="integrationEnabled" type="button" class="button secondary" :aria-pressed="drawerTab==='integration'" :disabled="blocked" @click="drawerTab='integration'">Интеграция</button>
                    </div>
                    <ScheduleRequestsPanel v-if="drawerTab==='requests'&&requestInterval&&requestsEndpoint" :key="requestKey"
                        :endpoint="requestsEndpoint" :context="requestInterval" :csrf="csrf" @lock="requestsLocked=$event" @changed="refreshAfterBooking"/>
                    <ExternalRentalPanel v-else-if="drawerTab==='external'&&externalEnabled&&requestInterval" :key="requestKey"
                        :endpoint="externalRentalsEndpoint" :search-endpoint="renterSearchEndpoint" :context="requestInterval"
                        :range="{from:model.dates[0],to:model.dates.at(-1)}" :grid-version="model.version" :allow-create="externalCreateAllowed" :csrf="csrf" @lock="requestsLocked=$event" @changed="refreshAfterBooking"/>
                    <IntegrationPreviewPanel v-else-if="drawerTab==='integration'&&integrationEnabled"
                        :key="courtId+'|'+active.date+'|'+active.start+'|'+model.version"
                        :endpoint="integrationEndpoint" :apply-endpoint="integrationApplyEndpoint" :venue-id="venueId" :court-id="String(courtId)"
                        :date="active.date" :start="active.start" :step="model.step" :timezone="model.timezone" :csrf="csrf" @lock="requestsLocked=$event" @changed="refreshAfterBooking"/>
                    <template v-else>
                    <p>{{ active.date }} · {{ clock(active.start) }}–{{ clock(active.end) }}</p>
                    <dl>
                        <dt>График работы</dt><dd>{{ active.hoursOpen===null?'Не задан':active.hoursOpen?'Открыт':'Закрыт' }} · {{ levelLabel[active.hoursLevel]||'—' }}</dd>
                        <dt>Источник графика</dt><dd>{{ sourceLabel[active.hoursSource] }}</dd>
                        <template v-if="courtId"><dt>Фактическая занятость</dt><dd>{{ occupancyLabels[active.occupancyStatus]||(active.occupancySource==='integration'?(externalLabel[active.externalStatus]||'Не определено'):'Нет ручного подтверждения') }}</dd>
                        <dt>Режим определения занятости</dt><dd>{{ model.occupancyEvidenceRequired?'Требуется подтверждение каждого интервала':model.integration?'По данным источника':'Условия аренды не настроены' }}</dd>
                        <dt>Канал данных</dt><dd>{{ occupancySources[active.occupancySource] }}<span v-if="active.externalStale"> · требуется обновление</span></dd>
                        <template v-if="active.occupancyObservedAt"><dt>Определено</dt><dd>{{ new Date(active.occupancyObservedAt).toLocaleString('ru-RU',{timeZone:model.timezone}) }}</dd></template></template>
                        <template v-if="active.hoursOverride"><dt>Ручное исключение на дату</dt><dd>{{ {open:'Открыт',closed:'Закрыт',mixed:'Частично'}[active.hoursOverride] }}</dd></template>
                        <template v-if="!active.hoursEditable&&model.permissions.hours"><dt>График защищён</dt><dd>Настройте исходный график или выберите зал.</dd></template>
                        <template v-if="activeTariff">
                            <dt>Стоимость за шаг</dt><dd>{{ formatMinor(activeTariff.minor) }} · {{ levelLabel[activeTariff.level]||'—' }}</dd>
                            <dt>Источник стоимости</dt><dd>{{ sourceLabel[activeTariff.source] }} ({{ ruleLabel[activeTariff.rule]||'—' }})</dd>
                        </template>
                        <template v-if="active.externalStatus"><dt>Данные интеграции</dt><dd>{{ externalLabel[active.externalStatus]||'Неизвестно' }}</dd></template>
                        <template v-if="active.protected"><dt>Защищённый интервал</dt><dd>{{ protectionLabel[active.protection]||'Изменение недоступно' }}</dd></template>
                    </dl>
                    <fieldset v-if="actionOptions.length" :disabled="blocked"><legend>Объём выделения</legend>
                        <label v-for="[key,label] in scopeOptions" :key="key"><input type="radio" name="studio-scope" :checked="scope===key" @change="setScope(key)"> {{ label }}</label>
                    </fieldset>
                    <label v-if="actionOptions.length" class="management-studio__field">Применять в пределах<select v-model="effect" :disabled="blocked" @change="confirming=false"><option value="week">Текущая неделя</option><option value="period">Весь выбранный период</option></select></label>
                    <div v-if="actionOptions.length" class="management-studio__counts">
                        <span>Выделено <strong>{{ plan.selected.length }}</strong></span>
                        <span>Доступно для действия <strong>{{ plan.eligible.length }}</strong></span>
                        <span>Будет пропущено <strong>{{ plan.protected.length }}</strong></span>
                    </div>
                    <p v-if="draftAction==='occupancy'&&model.occupancyEvidenceRequired" class="muted">Часы работы и цена не подтверждают свободу времени. Сброс ручного факта вернёт статус «Не определено».</p>
                    <div v-if="actionOptions.length" class="management-studio__draft">
                        <strong>Подготовка изменений</strong>
                        <template v-if="draftAction==='price'">
                            <label class="management-studio__field">Действие<select v-model="priceOperation" :disabled="blocked" @change="confirming=false"><option value="set">Установить цену на даты</option><option value="clear">Сбросить ручную цену на даты</option></select></label>
                            <label v-if="priceOperation==='set'" class="management-studio__field">Новая цена за шаг<input v-model="draftPrice" :disabled="blocked" @input="confirming=false" inputmode="decimal" placeholder="Например, 3500"></label>
                            <p class="muted">Только выбранный тариф и даты. Недельные правила, другой тариф и импорт не изменяются.</p>
                        </template>
                        <template v-else-if="draftAction==='occupancy'">
                            <label class="management-studio__field">Фактическая занятость<select v-model="draftOccupancy" :disabled="blocked" @change="confirming=false"><option value="available">Свободно</option><option value="booked">Занято</option><option value="unknown">Не определено</option><option value="clear">Сбросить ручное определение</option></select></label>
                            <p class="muted">Ручное подтверждение для выбранного зала. Не меняет график, цену и существующие аренды. Не определено — только уточнение. Сброс возвращает прежнее правило.</p>
                        </template>
                        <template v-else>
                            <label class="management-studio__field">График<select v-model="draftAvailability" :disabled="blocked" @change="confirming=false"><option value="closed">Закрыть</option><option value="open">Открыть</option><option value="clear">Сбросить ручное исключение</option></select></label>
                            <p class="muted">Только выбранные даты и часы. Сброс возвращает исходный график; закрытие площадки нельзя обойти на уровне зала.</p>
                        </template>
                        <p v-if="plan.selected.length>2000" role="status">Не более 2000 ячеек за операцию.</p>
                        <button v-if="!confirming" type="button" class="button secondary" :disabled="!canApply||applying" @click="confirming=true">Проверить изменения</button>
                        <template v-else>
                            <p>Применить к {{ plan.eligible.length }} доступным ячейкам? {{ plan.protected.length }} будут пропущены.</p>
                            <button type="button" class="button primary" :disabled="!canApply||applying" @click="applyChanges">{{ applying?'Сохранение…':'Применить' }}</button>
                            <button type="button" class="button secondary" :disabled="blocked" @click="confirming=false">Отмена</button>
                        </template>
                    </div>
                    </template>
                </aside>
                <div ref="gridShell" class="management-studio__grid">
                    <ScheduleStudio :date-range="{from: model.dates[0],to:model.dates.at(-1)}" :time-range="timeRange" :days="model.days" :step="model.step"
                        :venue-name="venueName" :court-name="target?.label||''" mode="edit" layout="full" :show-header="false"
                        :loading="blocked||loading" :show-prices="model.permissions.prices&&draftAction==='price'" :management-field="draftAction" :show-legend="false" :selected-starts="selectedStarts" :price-scope="priceScope"
                        :currency="model.currency||'RUB'" :currency-exponent="model.exponent" @select-slot="selectSlot"/>
                    <p class="muted">Пунктир — наследуемые параметры; штриховка — защищённый интервал. Shift + нажатие — диапазон.</p>
                </div>
            </div>
        </template>
    </section>
</template>
<style>
.management-studio{min-width:0}.management-studio__controls,.management-studio__meta{display:flex;flex-wrap:wrap;gap:12px;align-items:end;margin-block:12px}.management-studio__controls label,.management-studio__field{display:grid;gap:4px;font-size:12px}.management-studio__controls input,.management-studio__controls select,.management-studio__field input,.management-studio__field select{min-width:0;border:1px solid var(--line);border-radius:8px;padding:8px;background:var(--field,var(--surface));color:var(--text);font:inherit}.management-studio__meta{font-size:12px;align-items:center;color:var(--muted)}.management-studio__meta label{display:flex;align-items:center;gap:5px}.management-studio__workspace{display:grid;grid-template-columns:minmax(0,1fr);gap:10px;min-width:0}.management-studio__workspace.has-selection{grid-template-columns: minmax(210px,270px) minmax(0,1fr)}.management-studio__grid{min-width:0}.management-studio__drawer{min-width:0;border:1px solid var(--line);border-radius:12px;padding:12px;max-height:min(65vh,680px);overflow:auto;font-size:12px}.management-studio__drawer-heading{display:flex;justify-content:space-between;align-items:center;gap:4px}.management-studio__drawer dl{display:grid;gap:4px}.management-studio__drawer dt{color:var(--muted);font-size:11px}.management-studio__drawer dd{margin:0 0 6px;overflow-wrap:anywhere}.management-studio__drawer fieldset{display:grid;gap:5px;margin-block:10px;padding:8px;border:1px solid var(--line);border-radius:8px}.management-studio__drawer fieldset label{display:flex;align-items:center;gap:6px}.management-studio__counts{display:grid;gap:5px;padding:10px 0}.management-studio__counts span{display:flex;justify-content:space-between}.management-studio__draft{display:grid;gap:8px;border-top:1px solid var(--line);padding-top:10px}.management-studio__error{color:var(--danger,#b42318)}@media(max-width:900px){.management-studio__workspace.has-selection{grid-template-columns:minmax(0,1fr)}.management-studio__drawer{max-height:300px}}
.management-studio__tabs{display:flex;gap:6px;margin-block:8px}.management-studio__tabs button{flex:1;min-width:0;white-space:normal}.management-studio__tabs [aria-pressed=true]{border-color:var(--accent);color:var(--accent)}
</style>
