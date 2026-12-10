<script setup>
import {computed,ref,shallowRef,onBeforeUnmount} from 'vue';
import {projectIntegrationPreview} from './integration-preview.js';
const props=defineProps({endpoint:String,applyEndpoint:String,venueId:String,courtId:String,date:String,start:Number,step:Number,timezone:String,csrf:String,provider:String,showProvider:Boolean});
const emit=defineEmits(['changed','lock']);
const scope=ref('cell'),result=shallowRef(null),loading=ref(false),applying=ref(false),confirming=ref(false),error=ref(''),changedOnly=ref(true);
let controller=null;
const clock=value=>String(Math.floor(value/60)).padStart(2,'0')+':'+String(value%60).padStart(2,'0');
const labels={available:'Свободно',booked:'Занято',unavailable:'Недоступно',unknown:'Не определено',requestable:'Уточнить'};
const money=(price,currency='RUB')=>price==null?'—':currency==='RUB'?new Intl.NumberFormat('ru-RU',{style:'currency',currency:'RUB'}).format(price/100):'—';
const rows=computed(()=>result.value?.rows.filter(row=>scope.value==='cell'||!changedOnly.value||row.changed||row.refreshNeeded)||[]);
const changes=computed(()=>result.value?.rows.filter(row=>row.changed||row.refreshNeeded).length||0);
function reset(){if(applying.value)return;controller?.abort();result.value=null;loading.value=false;confirming.value=false;error.value='';}
async function preview(){
    reset();const read=new AbortController();controller=read;loading.value=true;
    const expected={venueId:props.venueId,courtId:props.courtId,date:props.date,start:props.start,step:props.step,scope:scope.value,provider:props.provider};
    try{
        const url=new URL(props.endpoint,location.href);
        if(url.origin!==location.origin)throw new Error('Некорректный адрес источника');
        const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:read.signal,
            headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':props.csrf||''},
            body:JSON.stringify({court_id:props.courtId,scope:scope.value,date:props.date,start:props.start})});
        const data=await response.json();
        if(!response.ok)throw new Error(data.message||'Не удалось получить данные');
        const parsed=projectIntegrationPreview(data,expected);
        if(!read.signal.aborted)result.value=parsed;
    }catch(e){if(!read.signal.aborted)error.value=e.message;}
    finally{if(!read.signal.aborted)loading.value=false;}
}
async function apply(){
    if(applying.value||loading.value||!confirming.value||!result.value?.previewToken||!props.applyEndpoint)return;
    const token=result.value.previewToken,count=result.value.eligibleCount;
    applying.value=true;emit('lock',true);error.value='';confirming.value=false;
    try{
        const url=new URL(props.applyEndpoint,location.href);
        if(url.origin!==location.origin)throw new Error('Некорректный адрес применения');
        const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
            headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':props.csrf||''},
            body:JSON.stringify({court_id:props.courtId,preview_token:token})});
        const data=await response.json();
        if(!response.ok)throw new Error(data.message||'Не удалось применить данные');
        if(data.changed!==count)throw new Error('Результат не подтверждён');
        result.value=null;emit('changed');
    }catch(e){
        // A timeout may happen after commit. Never auto-replay the old token.
        result.value=null;error.value=e.message+'. Перед повтором запросите новые данные.';
    }finally{applying.value=false;emit('lock',false);}
}
onBeforeUnmount(()=>{controller?.abort();emit('lock',false);});
</script>
<template>
    <section class="integration-preview">
        <strong>{{ showProvider&&provider?'Данные '+provider:'Данные расписания' }}</strong>
        <label class="management-studio__field">Что проверить<select v-model="scope" :disabled="loading||applying" @change="reset">
            <option value="cell">Выбранная ячейка · {{ clock(start) }}</option><option value="day">День · {{ date }}</option>
            <option value="coverage">Весь доступный период</option>
        </select></label>
        <button type="button" class="button secondary" :disabled="loading||applying" @click="preview">{{ loading?'Получение данных…':error?'Повторить запрос':'Запросить данные' }}</button>
        <p v-if="error" role="alert" class="management-studio__error">{{ error }}</p>
        <template v-if="result">
            <p>Покрытие: {{ result.from }} — {{ result.to }}. Получено {{ new Date(result.observedAt).toLocaleString('ru-RU',{timeZone:props.timezone}) }}.</p>
            <p v-if="!result.complete" role="status">Источник вернул неполные данные. Неизвестные интервалы не считаются свободными.</p>
            <p>Изменений или повторных подтверждений: {{ changes }} из {{ result.rows.length }}.</p>
            <label v-if="scope!=='cell'"><input type="checkbox" v-model="changedOnly"> Только изменения и устаревшие</label>
            <p v-if="!rows.length">Изменений в выбранном диапазоне нет.</p>
            <article v-for="row in rows" :key="row.date+'|'+row.start" class="integration-preview__row">
                <strong>{{ row.date }} · {{ clock(row.start) }}–{{ clock(row.end) }}</strong>
                <span>На сайте: {{ labels[row.current.status] }} · {{ money(row.current.price,result.currentCurrency) }}</span>
                <span>Сохранённый источник: {{ labels[row.previous.status] }} · {{ money(row.previous.price) }}</span>
                <span>Новые данные: {{ labels[row.incoming.status] }} · {{ money(row.incoming.price) }}</span>
                <small v-if="row.protected">Защищено: {{ row.protection==='booking'?'аренда или заявка':'ручная корректировка' }}</small>
                <small v-else-if="row.eligible">{{ row.refreshNeeded&&!row.changed?'Повторно подтвердить актуальность':'Доступно для применения' }}</small><small v-else-if="row.changed||row.refreshNeeded">Применение не поддерживается для этого интервала</small>
            </article>
            <p class="muted">Предпросмотр. Ничего не изменено. Свежесть остальных интервалов не обновляется.</p>
            <template v-if="result.previewToken&&applyEndpoint">
                <p>Доступно для применения: {{ result.eligibleCount }}. Остальные изменения будут пропущены.</p>
                <button v-if="!confirming&&!applying" type="button" class="button secondary" @click="confirming=true">Проверить применение</button>
                <template v-if="confirming">
                    <p>Применить {{ result.eligibleCount }} изменений только в выбранном диапазоне?</p>
                    <button type="button" class="button primary" @click="apply">Применить</button>
                    <button type="button" class="button secondary" @click="confirming=false">Отмена</button>
                </template>
                <p v-if="applying" role="status">Применение…</p>
            </template>
            <p v-else-if="changes" class="muted">Безопасное применение недоступно. Проверьте актуальность и совпадение исходной сетки, ручные правила и защищённые интервалы.</p>
        </template>
    </section>
</template>
<style>
.integration-preview{display:grid;gap:8px;min-width:0}.integration-preview p{margin:0}.integration-preview__row{display:grid;gap:4px;padding:8px;border:1px solid var(--line);border-radius:8px;overflow-wrap:anywhere}.integration-preview__row small{color:var(--muted)}
</style>
