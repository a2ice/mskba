<script setup>
import {computed,ref,shallowRef,onMounted,onBeforeUnmount,nextTick} from 'vue';
import ScheduleStudio from './ScheduleStudio.vue';
import ScheduleRequestsPanel from './ScheduleRequestsPanel.vue';
import ExternalRentalPanel from './ExternalRentalPanel.vue';
import IntegrationPreviewPanel from './IntegrationPreviewPanel.vue';
import {scheduleDates,scheduleRows} from './calendar.js';
import {moveScheduleMonth,readStudioDisplay} from './studio-display.js';
import {resolveScheduleFocus} from './context-focus.js';
import {projectManagement,planManagementSelection,slotKey} from './management-projection.js';

const props=defineProps({endpoint:String,tariffEndpoint:String,hoursEndpoint:String,occupancyEndpoint:String,requestsEndpoint:String,externalRentalsEndpoint:String,renterSearchEndpoint:String,integrationEndpoint:String,integrationApplyEndpoint:String,csrf:String,venueId:String,venueName:String,targets:Array,today:String,initialField:String,autoLoad:Boolean,initialFocus:Object,settingsUrl:String,display:Object,initialRange:Object,initialTimeRange:Object,showProvider:Boolean});
const courtId=ref(props.initialFocus?.courtId??props.targets[0]?.id??'');
const from=ref(props.initialRange?.from??props.today),to=ref(props.initialRange?.to??props.today);
const model=shallowRef(null),loading=ref(false),error=ref('');
const selection=ref(null),anchor=ref(null),scope=ref('slot'),effect=ref('week'),priceScope=ref('whole');
const active=ref(null),timeRange=ref(props.initialTimeRange??{from:'00:00',to:'24:00'});
const display=ref(readStudioDisplay(props.display)),rangeDraft=ref({...timeRange.value}),menu=ref(null),contextOpen=ref(false);
const clipboard=ref(null),undoStack=ref([]),redoStack=ref([]);
const panel=ref(null),gridShell=ref(null),stickyBar=ref(null);
let tabsObserver=null;
const draftAction=ref(['hours','price','occupancy'].includes(props.initialField)?props.initialField:'price'),draftPrice=ref(''),draftAvailability=ref('closed'),draftOccupancy=ref('unknown'),priceOperation=ref('set');
const applying=ref(false),confirming=ref(false),notice=ref('');
const drawerTab=ref('parameters'),requestsLocked=ref(false);
const externalEnabled=computed(()=>!!props.externalRentalsEndpoint&&!!courtId.value&&model.value?.externalRecordsAllowed===true);
const externalCreateAllowed=computed(()=>!!selection.value&&selection.value.fromDay===selection.value.toDay&&scope.value==='slot');
const requestsEnabled=computed(()=>!!props.requestsEndpoint&&model.value?.requestsAllowed===true);
const integrationEnabled=computed(()=>!!props.integrationEndpoint&&model.value?.integration?.previewAllowed===true);
const blocked=computed(()=>applying.value||requestsLocked.value||loading.value);
const requestInterval=computed(()=>active.value?{
    venueId:props.venueId,courtId:courtId.value||null,date:active.value.date,
    start:selection.value&&selection.value.fromDay===selection.value.toDay?selection.value.start:active.value.start,
    end:selection.value&&selection.value.fromDay===selection.value.toDay?selection.value.end:active.value.end,
}:null);
const requestKey=computed(()=>JSON.stringify(requestInterval.value));
let drawerScroll=null;
const target=computed(()=>props.targets.find(item=>String(item.id)===String(courtId.value)));
const plan=computed(()=>planManagementSelection(model.value,timeRange.value,selection.value,scope.value,effect.value,draftAction.value,draftAction.value==='occupancy'?draftOccupancy.value:draftAvailability.value));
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
function resetSelection(){undoStack.value=[];redoStack.value=[];drawerTab.value='parameters';requestsLocked.value=false;confirming.value=false;drawerScroll=null;selection.value=null;anchor.value=null;active.value=null;scope.value='slot';effect.value='week';}
function defaultRange(){
    const day=new Date(props.today+'T00:00:00Z');day.setUTCDate(day.getUTCDate()+6);
    to.value=day.toISOString().slice(0,10);
}
if(!props.initialRange)defaultRange();
function dateChanged(){
    clipboard.value=null;controller?.abort();notice.value='';model.value=null;loading.value=false;error.value='';resetSelection();
    try{scheduleDates({from:from.value,to:to.value},31);}
    catch{error.value='Выберите корректный период до 31 дня.';return;}
    void load();
}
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
            if(!scheduleRows(result.step,timeRange.value).length)throw new Error('В выбранном диапазоне нет полного шага расписания. Измените видимые часы.');
            if(clipboard.value&&(clipboard.value.step!==result.step||clipboard.value.currency!==result.currency||clipboard.value.courtId!==expected.courtId))clipboard.value=null;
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
    if(requestsEnabled.value&&(slot.protection==='booking'||slot.inquiryCount>0||!actionOptions.value.length))drawerTab.value='requests';
    else if((drawerTab.value==='integration'&&!integrationEnabled.value)||(drawerTab.value==='external'&&!externalEnabled.value))drawerTab.value='parameters';
    selection.value={day:slot.date,fromDay:[first.date,slot.date].sort()[0],toDay:[first.date,slot.date].sort()[1],
        start:Math.min(first.start,slot.start),end:Math.max(first.end,slot.end)};
    draftPrice.value='';undoStack.value=[];redoStack.value=[];lastDraft=draftSnapshot();
    await nextTick();
    const cell=gridShell.value?.querySelector('[data-date="'+slot.date+'"][data-start="'+slot.start+'"]');
    if(cell&&sc){const c=cell.getBoundingClientRect(),r=sc.getBoundingClientRect();if(c.right>r.right)sc.scrollLeft+=c.right-r.right;else if(c.left<r.left+60)sc.scrollLeft+=c.left-r.left-60;}
}
function setScope(value){scope.value=value;confirming.value=false;}
function goRange(kind){
    if(blocked.value||loading.value)return;
    try{
        const range=kind==='today'?{from:props.today,to:props.today}:moveScheduleMonth({from:from.value,to:to.value},kind);
        if(kind==='today'){const day=new Date(props.today+'T00:00:00Z');day.setUTCDate(day.getUTCDate()+6);range.to=day.toISOString().slice(0,10);}
        from.value=range.from;to.value=range.to;void load();
    }catch{error.value='Выберите корректный период.';}
}
function openTab(tab){
    if(!active.value||blocked.value)return;
    drawerTab.value=tab;confirming.value=false;
}
function draftSnapshot(){return {field:draftAction.value,price:draftPrice.value,priceScope:priceScope.value,priceOperation:priceOperation.value,hours:draftAvailability.value,occupancy:draftOccupancy.value};}
function restoreDraft(value){
    draftAction.value=value.field;draftPrice.value=value.price;priceScope.value=value.priceScope;
    priceOperation.value=value.priceOperation;draftAvailability.value=value.hours;draftOccupancy.value=value.occupancy;confirming.value=false;
}
let lastDraft=null,replaying=false;
function recordDraft(){
    const next=draftSnapshot();
    if(!replaying&&active.value&&lastDraft&&JSON.stringify(next)!==JSON.stringify(lastDraft)){undoStack.value=[...undoStack.value.slice(-29),lastDraft];redoStack.value=[];}
    lastDraft=next;confirming.value=false;
}
function historyDraft(direction){
    if(blocked.value||!active.value)return;
    const source=direction==='undo'?undoStack:redoStack,target=direction==='undo'?redoStack:undoStack;
    if(!source.value.length)return;
    const previous=source.value.at(-1);
    source.value=source.value.slice(0,-1);target.value=[...target.value,draftSnapshot()];
    replaying=true;restoreDraft(previous);lastDraft=draftSnapshot();replaying=false;
}
function copySlot(){
    if(!active.value||!actionOptions.value.some(([k])=>k===draftAction.value))return;
    const field=draftAction.value,slot=active.value;
    if(field==='price'&&activeTariff.value)clipboard.value={step:model.value.step,currency:model.value.currency,courtId:courtId.value||null,field,priceScope:priceScope.value,priceOperation:'set',price:String(activeTariff.value.minor/10**model.value.exponent)};
    else if(field==='hours'&&slot.hoursOpen!==null)clipboard.value={step:model.value.step,currency:model.value.currency,courtId:courtId.value||null,field,hours:slot.hoursOpen?'open':'closed'};
    else if(field==='occupancy'&&slot.occupancyStatus)clipboard.value={step:model.value.step,currency:model.value.currency,courtId:courtId.value||null,field,occupancy:slot.occupancyStatus};
    else{notice.value='Нет подтверждённого значения для копирования.';return;}
    notice.value='Параметр скопирован. Вставка не сохраняет изменения.';
}
function pasteSlot(){
    if(!active.value||!clipboard.value||!actionOptions.value.some(([k])=>k===clipboard.value.field))return;
    if(clipboard.value.step!==model.value.step||clipboard.value.currency!==model.value.currency||clipboard.value.courtId!==(courtId.value||null)){clipboard.value=null;return;}
    const previous=draftSnapshot();restoreDraft({...previous,...clipboard.value});lastDraft=previous;recordDraft();
    drawerTab.value='parameters';notice.value='Параметр вставлен в черновик. Проверьте и подтвердите изменение.';
}
function applyDisplay(){
    try{
        if(!scheduleRows(model.value?.step??5,rangeDraft.value).length)throw new Error();
        timeRange.value={...rangeDraft.value};contextOpen.value=false;resetSelection();if(!model.value)void load();else error.value='';
    }catch{error.value='Укажите диапазон с хотя бы одним полным шагом расписания (00:00–24:00).';}
}
function toggleMenu(name){menu.value=menu.value===name?null:name;}
function menuAction(action){menu.value=null;action();}
function closeMenus(event){if(!event.target.closest?.('[data-studio-toolbar]'))menu.value=null;}
function escapeMenus(event){if(event.key==='Escape'){menu.value=null;contextOpen.value=false;}}
onMounted(()=>{
    document.addEventListener('click',closeMenus);document.addEventListener('keydown',escapeMenus);
    const tabs=stickyBar.value?.closest('.app-venue-editor')?.querySelector('.app-venue-editor__tabs');
    if(tabs&&stickyBar.value){
        const measure=()=>stickyBar.value?.style.setProperty('--studio-editor-tabs-height',tabs.getBoundingClientRect().height+'px');
        measure();
        if(typeof ResizeObserver!=='undefined'){tabsObserver=new ResizeObserver(measure);tabsObserver.observe(tabs);}
    }
});
onBeforeUnmount(()=>{tabsObserver?.disconnect();document.removeEventListener('click',closeMenus);document.removeEventListener('keydown',escapeMenus);});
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
        if(response.status===409){
            // A concurrent refresh or another editor may change availability.
            // Re-read the authoritative grid; never replay a stale write.
            confirming.value=false;
            await load({keepSelection:false});
            if(model.value)notice.value='Расписание обновлено. Изменения не сохранены. Выберите интервал заново и проверьте параметры.';
            return;
        }
        if(!response.ok)throw new Error(Object.values(data.errors||{}).flat()[0]||data.message||'Не удалось сохранить параметры');
        notice.value='Сохранено: '+data.changed+' · защищённых пропущено: '+data.skipped;undoStack.value=[];redoStack.value=[];lastDraft=draftSnapshot();
        applying.value=false;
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
    if(requestsEnabled.value)drawerTab.value='requests';
    await nextTick();
    gridShell.value?.querySelector('[data-date="'+focus.date+'"][data-start="'+focus.start+'"]')?.scrollIntoView({block:'nearest',inline:'nearest'});
});
onBeforeUnmount(()=>controller?.abort());
</script>

<template>
    <section class="panel app-venue-editor__panel management-studio">
        <h2 v-if="display.header">Расписание и аренда</h2>
        <p v-if="display.header" class="muted">Рабочая сетка. Период до 31 дня; тарифы за один шаг без комиссий и индивидуальных скидок.</p>
        <div ref="stickyBar" class="management-studio__sticky-bar">
        <nav v-if="display.toolbar" class="management-studio__toolbar" data-studio-toolbar aria-label="Меню расписания">
            <div class="management-studio__menu"><button type="button" class="button secondary" :aria-expanded="menu==='schedule'" @click="toggleMenu('schedule')">Расписание ▾</button>
                <div v-if="menu==='schedule'" class="management-studio__dropdown"><button type="button" :disabled="blocked||loading" @click="menuAction(()=>goRange('today'))">Сегодня</button><button type="button" :disabled="blocked||loading" @click="menuAction(()=>goRange(-1))">Предыдущий месяц</button><button type="button" :disabled="blocked||loading" @click="menuAction(()=>goRange(1))">Следующий месяц</button><button type="button" :disabled="blocked||loading" @click="menuAction(()=>load({keepSelection:true}))">Обновить</button></div>
            </div>
            <div v-if="actionOptions.length" class="management-studio__menu"><button type="button" class="button secondary" :aria-expanded="menu==='edit'" @click="toggleMenu('edit')">Правка ▾</button>
                <div v-if="menu==='edit'" class="management-studio__dropdown"><button type="button" :disabled="blocked||!undoStack.length" @click="menuAction(()=>historyDraft('undo'))">Отменить правку черновика</button><button type="button" :disabled="blocked||!redoStack.length" @click="menuAction(()=>historyDraft('redo'))">Повторить правку черновика</button><button type="button" :disabled="blocked||!active" @click="menuAction(copySlot)">Копировать параметр слота</button><button type="button" :disabled="blocked||!active||!clipboard" @click="menuAction(pasteSlot)">Вставить параметр в черновик</button></div>
            </div>
            <div v-if="actionOptions.length" class="management-studio__menu"><button type="button" class="button secondary" :aria-expanded="menu==='selection'" @click="toggleMenu('selection')">Выделение ▾</button>
                <div v-if="menu==='selection'" class="management-studio__dropdown"><button v-for="[key,label] in scopeOptions" :key="key" type="button" :disabled="blocked||!active" @click="menuAction(()=>setScope(key))">{{label}}</button><button type="button" :disabled="blocked||!active" @click="menuAction(closeSelection)">Снять выделение</button></div>
            </div>
            <div v-if="requestsEnabled||externalEnabled" class="management-studio__menu"><button type="button" class="button secondary" :aria-expanded="menu==='rental'" @click="toggleMenu('rental')">Аренда ▾</button>
                <div v-if="menu==='rental'" class="management-studio__dropdown"><button v-if="requestsEnabled" type="button" :disabled="blocked||!active" @click="menuAction(()=>openTab('requests'))">Заявки выбранного интервала</button><button v-if="externalEnabled" type="button" :disabled="blocked||!active" @click="menuAction(()=>openTab('external'))">Внешние аренды</button></div>
            </div>
            <div class="management-studio__menu"><button type="button" class="button secondary" :aria-expanded="menu==='view'" @click="toggleMenu('view')">Вид ▾</button>
                <div v-if="menu==='view'" class="management-studio__dropdown"><button type="button" @click="menuAction(()=>display.density=display.density==='compact'?'normal':'compact')">Обычная / компактная сетка</button><button type="button" @click="menuAction(()=>display.prices=!display.prices)">{{display.prices?'Скрыть цены':'Показать цены'}}</button><button type="button" @click="menuAction(()=>display.legend=!display.legend)">{{display.legend?'Скрыть легенду':'Показать легенду'}}</button><button type="button" :disabled="blocked" @click="menuAction(()=>{rangeDraft={...timeRange};contextOpen=true})">Настроить видимые часы</button></div>
            </div>
            <div v-if="settingsUrl||integrationEnabled" class="management-studio__menu"><button type="button" class="button secondary" :aria-expanded="menu==='settings'" @click="toggleMenu('settings')">Настройки ▾</button>
                <div v-if="menu==='settings'" class="management-studio__dropdown"><a v-if="settingsUrl" :href="blocked?undefined:settingsUrl" :aria-disabled="blocked">Временной шаг и правила аренды</a><button v-if="integrationEnabled" type="button" :disabled="blocked||!active" @click="menuAction(()=>openTab('integration'))">Интеграция</button></div>
            </div>
        </nav>
        <form v-if="contextOpen" class="management-studio__controls" @submit.prevent="applyDisplay">
            <label>От (ЧЧ:ММ)<input v-model="rangeDraft.from" required pattern="[0-2][0-9]:[0-5][0-9]"></label><label>До (ЧЧ:ММ)<input v-model="rangeDraft.to" required pattern="[0-2][0-9]:[0-5][0-9]"></label><button type="submit" class="button primary" :disabled="blocked">Применить вид</button><button type="button" class="button secondary" @click="contextOpen=false">Отмена</button>
        </form>
        <form v-if="display.navigation||display.venue" class="management-studio__controls" @submit.prevent="load">
            <label v-if="display.venue">Площадка / зал<select v-model="courtId" :disabled="applying||requestsLocked" @change="dateChanged"><option v-for="item in targets" :key="item.id" :value="item.id">{{ item.label }}</option></select></label>
            <label v-if="display.navigation">Начало<input v-model="from" :disabled="applying||requestsLocked" type="date" required @change="dateChanged"></label>
            <label v-if="display.navigation">Конец<input v-model="to" :disabled="applying||requestsLocked" type="date" required @change="dateChanged"></label>
            <span v-if="loading&&!model" role="status" class="muted">Загружаем расписание…</span>
        </form>
            <div v-if="model" class="management-studio__meta">
                <span>Шаг: {{ model.step }} мин</span><span>{{ model.timezone }}</span>
                <span v-if="model.minimum">Минимум {{ model.minimum }} мин</span>
                <span v-if="model.maximum">Максимум {{ model.maximum }} мин</span>
                <label v-if="actionOptions.length>1">Параметр<select v-model="draftAction" :disabled="blocked" @change="recordDraft"><option v-for="[key,label] in actionOptions" :key="key" :value="key">{{ label }}</option></select></label>
                <label v-if="model.permissions.prices&&draftAction==='price'">Тариф<select v-model="priceScope" :disabled="blocked" @change="recordDraft"><option value="whole">Весь зал</option><option value="half">Половина</option></select></label>
            </div>
        </div>
        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" class="management-studio__error" role="alert">{{ error }}</p>
        <template v-if="model">
            <p class="management-studio__source muted" v-if="!courtId">Общие правила площадки. Индивидуальные тарифы залов имеют приоритет. Для изменения цены конкретного зала выберите его в фильтре. Заявки любого зала защищены.</p>
            <p class="muted" v-if="model.sharedHoursProtected">Общие часы площадки защищены: один или несколько залов используют внешний источник. Выберите конкретный зал.</p>
            <p class="management-studio__source muted" v-if="model.integration&&showProvider">Интеграция: {{ model.integration.provider }} · {{ model.integration.from }} — {{ model.integration.to }} · обновлено {{ new Date(model.integration.observedAt).toLocaleString('ru-RU',{timeZone:model.timezone}) }}<span v-if="model.integration.stale"> · исходный снимок устарел</span></p>
            <p class="management-studio__source muted" v-else-if="model.integration?.stale">Данные расписания требуют обновления.</p>
            <div class="management-studio__workspace" :class="{'has-selection':active}">
                <aside v-if="active" ref="panel" class="management-studio__drawer">
                    <div class="management-studio__drawer-heading"><strong>Параметры интервала</strong><button class="button secondary" type="button" aria-label="Закрыть параметры" :disabled="blocked" @click="closeSelection">×</button></div>
                    <div v-if="requestsEnabled||integrationEnabled||externalEnabled" class="management-studio__tabs">
                        <button type="button" class="button secondary" :aria-pressed="drawerTab==='parameters'" :disabled="blocked" @click="drawerTab='parameters'">Параметры</button>
                        <button v-if="requestsEnabled" type="button" class="button secondary" :aria-pressed="drawerTab==='requests'" :disabled="blocked" @click="drawerTab='requests'">Заявки</button>
                        <button v-if="externalEnabled" type="button" class="button secondary" :aria-pressed="drawerTab==='external'" :disabled="blocked" @click="drawerTab='external'">Внешние аренды</button>
                        <button v-if="integrationEnabled" type="button" class="button secondary" :aria-pressed="drawerTab==='integration'" :disabled="blocked" @click="drawerTab='integration'">Интеграция</button>
                    </div>
                    <ScheduleRequestsPanel v-if="drawerTab==='requests'&&requestInterval&&requestsEnabled" :key="requestKey"
                        :endpoint="requestsEndpoint" :context="requestInterval" :csrf="csrf" @lock="requestsLocked=$event" @changed="refreshAfterBooking"/>
                    <ExternalRentalPanel v-else-if="drawerTab==='external'&&externalEnabled&&requestInterval" :key="requestKey"
                        :endpoint="externalRentalsEndpoint" :search-endpoint="renterSearchEndpoint" :context="requestInterval"
                        :range="{from:model.dates[0],to:model.dates.at(-1)}" :grid-version="model.version" :allow-create="externalCreateAllowed" :csrf="csrf" @lock="requestsLocked=$event" @changed="refreshAfterBooking"/>
                    <IntegrationPreviewPanel v-else-if="drawerTab==='integration'&&integrationEnabled"
                        :key="courtId+'|'+active.date+'|'+active.start+'|'+model.version"
                        :endpoint="integrationEndpoint" :apply-endpoint="integrationApplyEndpoint" :venue-id="venueId" :court-id="String(courtId)"
                        :date="active.date" :start="active.start" :step="model.step" :timezone="model.timezone" :csrf="csrf" :provider="model.integration.provider" :show-provider="showProvider" @lock="requestsLocked=$event" @changed="refreshAfterBooking"/>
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
                    <label v-if="actionOptions.length" class="management-studio__field">Применять в пределах<select v-model="effect" :disabled="blocked" @change="recordDraft"><option value="week">Текущая неделя</option><option value="period">Весь выбранный период</option></select></label>
                    <div v-if="actionOptions.length" class="management-studio__counts">
                        <span>Выделено <strong>{{ plan.selected.length }}</strong></span>
                        <span>Доступно для действия <strong>{{ plan.eligible.length }}</strong></span>
                        <span>Будет пропущено <strong>{{ plan.protected.length }}</strong></span>
                    </div>
                    <p v-if="draftAction==='occupancy'&&model.occupancyEvidenceRequired" class="muted">Часы работы и цена не подтверждают свободу времени. Сброс ручного факта вернёт статус «Не определено».</p>
                    <div v-if="actionOptions.length" class="management-studio__draft">
                        <strong>Подготовка изменений</strong>
                        <template v-if="draftAction==='price'">
                            <label class="management-studio__field">Действие<select v-model="priceOperation" :disabled="blocked" @change="recordDraft"><option value="set">Установить цену на даты</option><option value="clear">Сбросить ручную цену на даты</option></select></label>
                            <label v-if="priceOperation==='set'" class="management-studio__field">Новая цена за шаг<input v-model="draftPrice" :disabled="blocked" @input="recordDraft" inputmode="decimal" placeholder="Например, 3500"></label>
                            <p class="muted">Только выбранный тариф и даты. Недельные правила, другой тариф и импорт не изменяются.</p>
                        </template>
                        <template v-else-if="draftAction==='occupancy'">
                            <label class="management-studio__field">Фактическая занятость<select v-model="draftOccupancy" :disabled="blocked" @change="recordDraft"><option value="available">Свободно</option><option value="booked">Занято</option><option value="unknown">Не определено</option><option value="clear">Сбросить ручное определение</option></select></label>
                            <p class="muted">Ручное подтверждение для выбранного зала. Не меняет график, цену и существующие аренды. Не определено — только уточнение. Сброс возвращает прежнее правило.</p>
                        </template>
                        <template v-else>
                            <label class="management-studio__field">График<select v-model="draftAvailability" :disabled="blocked" @change="recordDraft"><option value="closed">Закрыть</option><option value="open">Открыть</option><option value="clear">Сбросить ручное исключение</option></select></label>
                            <p class="muted">Только выбранные даты и часы. Сброс возвращает исходный график; закрытие площадки нельзя обойти на уровне зала.</p>
                        </template>
                        <p v-if="plan.selected.length>2000" role="status">Не более 2000 ячеек за операцию.</p>
                        <button v-if="!confirming" type="button" class="button secondary" :disabled="!canApply||blocked" @click="confirming=true">Проверить изменения</button>
                        <template v-else>
                            <p>Применить к {{ plan.eligible.length }} доступным ячейкам? {{ plan.protected.length }} будут пропущены.</p>
                            <button type="button" class="button primary" :disabled="!canApply||blocked" @click="applyChanges">{{ applying?'Сохранение…':loading?'Обновление…':'Применить' }}</button>
                            <button type="button" class="button secondary" :disabled="blocked" @click="confirming=false">Отмена</button>
                        </template>
                    </div>
                    </template>
                </aside>
                <div ref="gridShell" class="management-studio__grid">
                    <ScheduleStudio :date-range="{from: model.dates[0],to:model.dates.at(-1)}" :time-range="timeRange" :days="model.days" :step="model.step"
                        :venue-name="venueName" :court-name="target?.label||''" mode="edit" :layout="display.density==='compact'?'compact':'full'" :show-header="false"
                        :loading="blocked||loading" :show-prices="display.prices&&model.permissions.prices&&draftAction==='price'" :management-field="draftAction" :show-legend="display.legend" :selected-starts="selectedStarts" :price-scope="priceScope"
                        :currency="model.currency||'RUB'" :currency-exponent="model.exponent" @select-slot="selectSlot"/>
                    <p class="muted">Пунктир — наследуемые параметры; штриховка — защищённый интервал. Shift + нажатие — диапазон.</p>
                </div>
            </div>
        </template>
    </section>
</template>
<style>
.management-studio{min-width:0}.management-studio__controls,.management-studio__meta{display:flex;flex-wrap:wrap;gap:12px;align-items:end;margin-block:12px}.management-studio__controls label,.management-studio__field{display:grid;gap:4px;font-size:12px}.management-studio__controls input,.management-studio__controls select,.management-studio__field input,.management-studio__field select{min-width:0;border:1px solid var(--line);border-radius:8px;padding:8px;background:var(--field,var(--surface));color:var(--text);font:inherit}.management-studio__meta{font-size:12px;align-items:center;color:var(--muted)}.management-studio__meta label{display:flex;align-items:center;gap:5px}.management-studio__workspace{display:grid;grid-template-columns:minmax(0,1fr);gap:10px;min-width:0}.management-studio__workspace.has-selection{grid-template-columns: minmax(210px,270px) minmax(0,1fr)}.management-studio__grid{min-width:0}.management-studio__drawer{min-width:0;border:1px solid var(--line);border-radius:12px;padding:12px;max-height:min(65vh,680px);overflow:auto;font-size:12px}.management-studio__drawer-heading{display:flex;justify-content:space-between;align-items:center;gap:4px}.management-studio__drawer dl{display:grid;gap:4px}.management-studio__drawer dt{color:var(--muted);font-size:11px}.management-studio__drawer dd{margin:0 0 6px;overflow-wrap:anywhere}.management-studio__drawer fieldset{display:grid;gap:5px;margin-block:10px;padding:8px;border:1px solid var(--line);border-radius:8px}.management-studio__drawer fieldset label{display:flex;align-items:center;gap:6px}.management-studio__counts{display:grid;gap:5px;padding:10px 0}.management-studio__counts span{display:flex;justify-content:space-between}.management-studio__draft{display:grid;gap:8px;border-top:1px solid var(--line);padding-top:10px}.management-studio__error{color:var(--danger,#b42318)}@media(max-width:900px){.management-studio__workspace.has-selection{grid-template-columns:minmax(0,1fr)}.management-studio__drawer{max-height:300px}}
.management-studio__tabs{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px;margin-block:10px}.management-studio .management-studio__tabs button{box-sizing:border-box;width:100%;min-width:0;min-height:36px;height:auto;padding:7px 5px;line-height:1.25;font-size:12px;white-space:normal;overflow-wrap:anywhere;text-align:center;border-radius:8px}.management-studio .management-studio__tabs [aria-pressed=true]{border-color:var(--accent);color:var(--accent);background:color-mix(in srgb,var(--accent) 10%,var(--surface,#fff))}
.management-studio__toolbar{display:flex;flex-wrap:wrap;gap:6px;margin-block:12px}.management-studio__menu{position:relative}.management-studio__dropdown{position:absolute;inset-block-start:100%;inset-inline-start:0;z-index:40;min-width:190px;max-width:min(280px,80vw);display:grid;background:var(--surface,#fff);border:1px solid var(--line);border-radius:8px;padding:4px;box-shadow:0 6px 20px #0002}.management-studio__dropdown button,.management-studio__dropdown a{color:var(--text);background:none;text-align:start;padding:9px;border:0;border-radius:4px;font:inherit;white-space:normal}.management-studio__dropdown button:hover,.management-studio__dropdown a:hover{background:var(--field,var(--surface))}.management-studio__dropdown button:disabled{opacity:.45;cursor:not-allowed}

.management-studio form.management-studio__controls{display:flex;flex-flow:row wrap;justify-content:flex-start;align-items:flex-end;align-content:flex-start;width:100%;gap:10px 12px;margin:12px 0;min-height:0}
.management-studio form.management-studio__controls>label{flex:0 1 auto;min-width:0;width:auto;margin:0;align-items:start;justify-items:stretch}
.management-studio form.management-studio__controls>label:first-child{flex:1 1 180px;max-width:260px}
.management-studio form.management-studio__controls>button{flex:0 0 auto;width:auto;min-height:42px;margin:0}
.management-studio .management-studio__meta{gap:8px 12px;margin:10px 0;align-items:center}
.management-studio .management-studio__meta label{display:flex;flex-flow:row nowrap;align-items:center;gap:7px;min-width:0;margin:0}
.management-studio select,.management-studio input:not([type=radio]):not([type=checkbox]){box-sizing:border-box;min-height:40px;border:1px solid var(--line);border-radius:8px;background-color:var(--field,var(--surface));color:var(--text);font:inherit;padding:8px 10px;max-width:100%;margin:0}
.management-studio select{appearance:none;padding-inline-end:30px;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' fill='none'%3E%3Cpath d='m4 6 4 4 4-4' stroke='%237b8792' stroke-width='1.5' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");background-position:right 9px center;background-size:16px;background-repeat:no-repeat;cursor:pointer}
.management-studio select:focus-visible,.management-studio input:focus-visible{outline:2px solid var(--accent);outline-offset:1px}
.management-studio select:disabled{opacity:.55;cursor:not-allowed}
.management-studio .management-studio__meta select{min-height:36px;font-size:12px}
.management-studio .management-studio__source{font-size:12px;margin:8px 0}
@media(max-width:600px){.management-studio form.management-studio__controls>label:first-child{flex-basis:100%;max-width:none}.management-studio form.management-studio__controls>label:not(:first-child){flex:1 1 120px}.management-studio form.management-studio__controls>button{flex:1 1 100%}.management-studio .management-studio__meta label{flex:1 1 145px}.management-studio .management-studio__meta select{flex:1}}
/* Isolate the table's sticky cells below the independently sticky menu layer. */
.management-studio__sticky-bar{position:sticky;top:var(--studio-sticky-top,64px);z-index:16;align-self:start;min-width:0;background:var(--surface,#fff);padding:4px 0;overflow:visible}
.app-venue-editor .management-studio__sticky-bar{top:calc(var(--app-sticky-offset,124px) + var(--studio-editor-tabs-height,64px))}
.management-studio__workspace{position:relative;z-index:0;isolation:isolate}
.management-studio__sticky-bar .management-studio__toolbar{position:relative;z-index:2;margin-block:4px}
.management-studio__sticky-bar form.management-studio__controls{margin:8px 0}
.management-studio__sticky-bar .management-studio__meta{margin:6px 0}
.management-studio__dropdown{max-height:min(50dvh,360px);overflow-y:auto;overscroll-behavior:contain}
@media(max-width:760px){.app-venue-editor .management-studio__sticky-bar{top:calc(var(--app-sticky-offset,124px) + 54px + var(--studio-editor-tabs-height,58px))}}
@media(max-height:500px){.management-studio__sticky-bar{position:relative;top:auto!important}}
</style>
