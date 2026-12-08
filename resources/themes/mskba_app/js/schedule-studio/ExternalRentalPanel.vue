<script setup>
import {computed,onBeforeUnmount,onMounted,ref,shallowRef,watch} from 'vue';
import {sameOriginPath} from './request-context.js';
import {formatExternalAmount as major,parseExternalAmount as minor} from './external-rental-amount.js';

const props=defineProps({endpoint:{type:String,required:true},searchEndpoint:String,context:{type:Object,required:true},
    gridVersion:String,range:Object,csrf:String,allowCreate:Boolean});
const emit=defineEmits(['changed','lock']);
const data=shallowRef(null),draft=ref(null),pending=shallowRef(null);
const loading=ref(false),busy=ref(false),error=ref(''),notice=ref(''),query=ref(''),results=ref([]),searching=ref(false);
let listController=null,searchController=null,disposed=false;
const locked=computed(()=>busy.value||pending.value!==null);
watch(locked,value=>emit('lock',value),{flush:'sync'});
const scopes={whole:'Весь зал',half_a:'Половина A',half_b:'Половина B'};
const clock=n=>String(Math.floor(n/60)).padStart(2,'0')+':'+String(n%60).padStart(2,'0');
const fmt=value=>new Intl.DateTimeFormat('ru-RU',{timeZone:data.value.timezone,day:'numeric',month:'short',hour:'2-digit',minute:'2-digit'}).format(new Date(value));
const interval=row=>fmt(row.starts_at)+' — '+fmt(row.ends_at);
function renterName(row){
    if(row.renter_kind==='label')return row.renter_label;
    if(row.renter_kind==='user')return row.renter_username||'Пользователь (скрыт)';
    return 'Неизвестен';
}
function linkPath(value){try{return sameOriginPath(value,location.href);}catch{return null;}}
function endpoint(value){return new URL(sameOriginPath(value,location.href),location.href);}
function clearSearch(){searchController?.abort();results.value=[];query.value='';searching.value=false;}
async function loadList(){
    listController?.abort();const read=new AbortController();listController=read;
    loading.value=true;error.value='';
    try{
        const url=endpoint(props.endpoint);
        for(const key of ['date','start','end'])url.searchParams.set(key,String(props.context[key]));
        url.searchParams.set('court_id',String(props.context.courtId));
        const response=await fetch(url,{signal:read.signal,credentials:'same-origin',cache:'no-store',redirect:'error',headers:{Accept:'application/json'}});
        const payload=await response.json();
        if(!response.ok)throw new Error(payload.message||'Нет доступа к внешним арендам.');
        if(String(payload.venue_id)!==String(props.context.venueId)||String(payload.court_id)!==String(props.context.courtId)
            ||payload.date!==props.context.date||payload.start!==props.context.start||payload.end!==props.context.end||typeof payload.timezone!=='string'
            ||!Array.isArray(payload.records)||payload.records.length>100||!Array.isArray(payload.scopes)
            ||payload.records.some(row=>typeof row.record_key!=='string'||!Number.isSafeInteger(row.version)
                ||String(row.court_id)!==String(props.context.courtId)||!Number.isFinite(Date.parse(row.starts_at))
                ||!Number.isFinite(Date.parse(row.ends_at))))throw new Error('Некорректный ответ внешних аренд.');
        new Intl.DateTimeFormat('ru-RU',{timeZone:payload.timezone});
        if(!read.signal.aborted&&!disposed)data.value=payload;
    }catch(e){if(!read.signal.aborted&&!disposed){data.value=null;error.value=e.message;}}
    finally{if(!read.signal.aborted)loading.value=false;}
}
function startCreate(){
    if(locked.value||!data.value?.can_create||!props.allowCreate)return;
    try{
        draft.value={mode:'record',recordKey:crypto.randomUUID(),renterKind:'unknown',renterChanged:true,
            renterId:null,renterName:'',renterLabel:'',note:'',amount:'',currency:'RUB',
            scope:data.value.scopes[0]||'whole',confirmed:false};
        error.value='';notice.value='';clearSearch();
    }catch{error.value='Не удалось подготовить безопасный идентификатор записи.';}
}
function edit(row){
    if(locked.value||!data.value?.can_edit)return;
    draft.value={mode:'update',recordKey:row.record_key,version:row.version,original:row,
        renterKind:row.renter_kind,renterChanged:false,renterId:row.renter_user_id,renterName:renterName(row),
        renterLabel:row.renter_label||'',note:row.internal_note||'',amount:major(row.financial?.agreed_amount_minor,row.financial?.currency),
        currency:row.financial?.currency||'RUB',scope:row.scope};
    error.value='';notice.value='';clearSearch();
}
function cancel(row){
    if(locked.value||!data.value?.can_cancel)return;
    draft.value={mode:'cancel',recordKey:row.record_key,version:row.version,original:row,reason:'',confirmed:false,detachConfirmed:false};
    error.value='';notice.value='';clearSearch();
}
function back(){if(locked.value)return;draft.value=null;error.value='';clearSearch();}
function changeRenter(){
    draft.value.renterChanged=true;draft.value.renterId=null;draft.value.renterName='';clearSearch();
}
function pick(user){
    if(!draft.value||locked.value||!Number.isSafeInteger(Number(user.id))||Number(user.id)<1)return;
    draft.value.renterId=Number(user.id);draft.value.renterName=user.username||user.name||'Пользователь';clearSearch();
}
function searchChanged(){searchController?.abort();results.value=[];searching.value=false;}
async function search(){
    if(locked.value||!props.searchEndpoint||query.value.trim().length<2)return;
    searchController?.abort();const read=new AbortController();searchController=read;
    searching.value=true;results.value=[];error.value='';
    try{
        const url=endpoint(props.searchEndpoint);url.searchParams.set('query',query.value.trim());
        const response=await fetch(url,{signal:read.signal,credentials:'same-origin',cache:'no-store',redirect:'error',headers:{Accept:'application/json'}});
        const payload=await response.json();
        if(!response.ok||!Array.isArray(payload.users))throw new Error('Не удалось найти пользователя.');
        if(!read.signal.aborted&&!disposed)results.value=payload.users.slice(0,15);
    }catch(e){if(!read.signal.aborted&&!disposed)error.value=e.message;}
    finally{if(!read.signal.aborted)searching.value=false;}
}
function prepare(){
    const d=draft.value;
    if(!d)throw new Error('Нет записи.');
    const body={operation:d.mode,court_id:Number(props.context.courtId),record_key:d.recordKey};
    if(d.mode==='cancel'){
        if(!d.confirmed||!d.reason.trim())throw new Error('Подтвердите фактическую отмену и укажите причину.');
        if(d.original.event_linked&&!d.detachConfirmed)throw new Error('Подтвердите снятие связи с мероприятием.');
        return {...body,record_version:d.version,reason:d.reason.trim(),cancel_confirmed:true,
            ...(d.original.event_linked?{detach_event:true,detach_event_confirmed:true}:{})};
    }
    if(d.mode==='record'){
        if(!props.allowCreate||!d.confirmed||!data.value.scopes.includes(d.scope))throw new Error('Подтвердите существующую внешнюю аренду.');
        Object.assign(body,{from:props.range.from,to:props.range.to,version:props.gridVersion,date:props.context.date,
            start:props.context.start,end:props.context.end,scope:d.scope,record_confirmed:true});
    }else body.record_version=d.version;
    if(d.mode==='record'||d.renterChanged){
        body.renter_kind=d.renterKind;
        if(d.renterKind==='user'){if(!d.renterId)throw new Error('Выберите пользователя.');body.renter_user_id=d.renterId;}
        if(d.renterKind==='label'){if(!d.renterLabel.trim())throw new Error('Укажите обозначение.');body.renter_label=d.renterLabel.trim();}
    }
    body.internal_note=d.note.trim()||null;
    if(data.value.can_view_payments){
        const currency=d.currency.trim().toUpperCase();
        body.agreed_amount_minor=d.amount.trim()?minor(d.amount,currency):null;
        body.currency=body.agreed_amount_minor===null?null:currency;
    }
    return body;
}
async function submit(){
    if(locked.value||loading.value)return;
    try{pending.value=prepare();await sendPending();}catch(e){error.value=e.message;}
}
async function sendPending(){
    if(busy.value||!pending.value)return;
    busy.value=true;error.value='';notice.value='';
    const body=pending.value;
    try{
        const response=await fetch(endpoint(props.endpoint),{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
            headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':props.csrf},
            body:JSON.stringify(body)});
        const payload=await response.json();
        if(disposed)return;
        if(!response.ok){
            if(response.status>=500)throw new Error('Результат не подтверждён сервером.');
            pending.value=null;
            if(response.status===403||response.status===409){draft.value=null;await loadList();emit('changed');}
            error.value=Object.values(payload.errors||{}).flat()[0]||payload.message||'Не удалось сохранить запись.';
            return;
        }
        if(payload.record_key!==body.record_key||!Number.isSafeInteger(payload.version)
            ||!(body.operation==='record'?['confirmed','cancelled'].includes(payload.status):payload.status===(body.operation==='cancel'?'cancelled':'confirmed')))throw new Error('Не удалось подтвердить результат.');
        pending.value=null;draft.value=null;clearSearch();
        notice.value=payload.status==='cancelled'?'Аренда уже отменена. Свобода времени определяется отдельно.':'Внешняя аренда сохранена.';
        emit('changed');await loadList();
    }catch(e){if(!disposed){error.value=e.message;notice.value='Результат неизвестен. Повтор использует исходный идентификатор и данные.';}}
    finally{busy.value=false;}
}
async function abandon(){
    if(busy.value)return;
    pending.value=null;draft.value=null;clearSearch();
    notice.value='Проверьте список перед новой записью.';emit('changed');await loadList();
}
onMounted(loadList);
onBeforeUnmount(()=>{disposed=true;listController?.abort();searchController?.abort();emit('lock',false);});
</script>

<template>
    <section class="external-rental-panel">
        <p class="muted">{{ context.date }} · {{ clock(context.start) }}–{{ clock(context.end) }}</p>
        <p v-if="error" role="alert" class="management-studio__error">{{ error }}</p>
        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="loading" role="status">Загрузка внешних аренд…</p>
        <template v-if="pending">
            <button type="button" class="button primary" :disabled="busy" @click="sendPending">Повторить исходную операцию</button>
            <button type="button" class="button secondary" :disabled="busy" @click="abandon">Проверить список и закрыть операцию</button>
        </template>
        <template v-if="!draft">
            <div class="external-rental-panel__heading"><strong>Внешние аренды</strong><button type="button" class="button secondary" :disabled="loading||locked" @click="loadList">↻</button></div>
            <template v-if="data">
                <article v-for="row in data.records" :key="row.record_key">
                    <strong>{{ renterName(row) }}</strong>
                    <span>{{ interval(row) }}</span>
                    <small>{{ scopes[row.scope] }} · Внешняя · Ручной ввод</small>
                    <span v-if="row.financial?.agreed_amount_minor!=null">{{ major(row.financial.agreed_amount_minor,row.financial.currency) }} {{ row.financial.currency }}</span>
                    <p v-if="row.internal_note" class="external-rental-panel__note">{{ row.internal_note }}</p>
                    <button v-if="data.can_edit" type="button" class="button secondary" :disabled="locked||loading" @click="edit(row)">Редактировать</button>
                    <a v-if="linkPath(row.link_url) && !locked && !loading" class="button secondary" :href="linkPath(row.link_url)">Связать с мероприятием</a>
                    <p v-if="row.event_linked" class="muted">Связано с мероприятием</p>
                    <button v-if="data.can_cancel" type="button" class="button secondary" :disabled="locked||loading" @click="cancel(row)">Зафиксировать отмену</button>
                </article>
                <p v-if="!data.records.length" class="muted">Нет внешних аренд в этом интервале.</p>
                <button v-if="data.can_create" type="button" class="button primary" :disabled="locked||loading||!allowCreate||!data.scopes.length" @click="startCreate">Добавить внешнюю аренду</button>
                <p v-if="data.can_create&&!allowCreate" class="muted">Выберите непрерывный диапазон одного дня.</p>
            </template>
        </template>
        <form v-else @submit.prevent="submit">
            <strong>{{ draft.mode==='record'?'Новая внешняя аренда':draft.mode==='update'?'Метаданные аренды':'Фиксация отмены' }}</strong>
            <span v-if="draft.original">{{ interval(draft.original) }}</span>
            <p class="muted">Канал: внешняя аренда · Источник: ручной ввод</p>
            <fieldset :disabled="locked||loading">
                <template v-if="draft.mode==='cancel'">
                    <p>Операция фиксирует уже состоявшуюся отмену вне MSKBA. Она не возвращает деньги и не подтверждает свободное время.</p>
                    <label>Причина<textarea v-model="draft.reason" maxlength="2000" rows="3" required/></label>
                    <label class="external-rental-panel__check"><input v-model="draft.confirmed" type="checkbox" required> Аренда фактически отменена</label>
                    <label v-if="draft.original.event_linked" class="external-rental-panel__check"><input v-model="draft.detachConfirmed" type="checkbox" required> Снять связь. Мероприятие не отменяется, организатор получит уведомление.</label>
                </template>
                <template v-else>
                    <label v-if="draft.mode==='record'">Область аренды<select v-model="draft.scope"><option v-for="scope in data.scopes" :key="scope" :value="scope">{{ scopes[scope] }}</option></select></label>
                    <template v-if="draft.renterChanged">
                        <label>Арендатор<select v-model="draft.renterKind" @change="changeRenter"><option value="user">Пользователь MSKBA</option><option value="label">Произвольное обозначение</option><option value="unknown">Неизвестен</option></select></label>
                        <label v-if="draft.renterKind==='label'">Обозначение<input v-model="draft.renterLabel" maxlength="150" required></label>
                        <template v-if="draft.renterKind==='user'">
                            <p v-if="draft.renterId">Выбран: {{ draft.renterName }}</p>
                            <button v-if="data.self" type="button" class="button secondary" @click="pick(data.self)">Я</button>
                            <label>Поиск пользователя<input v-model="query" @input="searchChanged" @keydown.enter.prevent="search" maxlength="100"></label>
                            <button type="button" class="button secondary" :disabled="query.trim().length<2||searching||!searchEndpoint" @click="search">Найти</button>
                            <button v-for="user in results" :key="user.id" type="button" class="button secondary" @click="pick(user)">{{ user.name||user.username }} · {{ user.username }}</button>
                        </template>
                    </template>
                    <template v-else><span>Арендатор: {{ draft.renterName }}</span><button type="button" class="button secondary" @click="changeRenter">Изменить арендатора</button></template>
                    <template v-if="data.can_view_payments">
                        <label>Согласованная стоимость<input v-model="draft.amount" inputmode="decimal" placeholder="Не определена"></label>
                        <label v-if="draft.amount.trim()">Валюта<input v-model="draft.currency" maxlength="3"></label>
                    </template>
                    <label>Внутренняя заметка<textarea v-model="draft.note" maxlength="2000" rows="3"/></label>
                    <p v-if="draft.mode==='record'" class="muted">Запись займёт выбранное время, но не создаст заявку, счёт или оплату MSKBA.</p>
                    <label v-if="draft.mode==='record'" class="external-rental-panel__check"><input v-model="draft.confirmed" type="checkbox" required> Аренда уже согласована вне MSKBA</label>
                </template>
            </fieldset>
            <button type="submit" class="button primary" :disabled="locked||loading">{{ draft.mode==='cancel'?'Зафиксировать отмену':'Сохранить' }}</button>
            <button type="button" class="button secondary" :disabled="locked" @click="back">Назад</button>
        </form>
    </section>
</template>

<style>
.external-rental-panel,.external-rental-panel article,.external-rental-panel form,.external-rental-panel fieldset,.external-rental-panel label{display:grid;gap:7px;min-width:0}.external-rental-panel p{margin:0}.external-rental-panel__heading{display:flex;justify-content:space-between;align-items:center;gap:4px}.external-rental-panel article{border:1px solid var(--line);border-radius:8px;padding:8px;overflow-wrap:anywhere}.external-rental-panel fieldset{border:0;padding:0;margin:0}.external-rental-panel input:not([type=checkbox]),.external-rental-panel select,.external-rental-panel textarea{width:100%;min-width:0;border:1px solid var(--line);border-radius:8px;padding:7px;background:var(--field,var(--surface));color:var(--text);font:inherit}.external-rental-panel .external-rental-panel__check{display:flex;align-items:center;gap:6px}.external-rental-panel__note{white-space:pre-wrap}.external-rental-panel .button{white-space:normal}
</style>
