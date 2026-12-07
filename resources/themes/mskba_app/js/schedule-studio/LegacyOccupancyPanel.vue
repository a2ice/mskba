<script setup>
import {computed,ref,shallowRef,onBeforeUnmount} from 'vue';
const props=defineProps({auditEndpoint:String,activateEndpoint:String,venueId:String,courtId:String,csrf:String,disabled:Boolean});
const emit=defineEmits(['lock','changed']);
const report=shallowRef(null),loading=ref(false),applying=ref(false),error=ref(''),reason=ref(''),confirmed=ref(false);
let request=null;
const labels={already_enabled:'Новый режим уже включён',integration_history:'Есть история интеграции — нужна отдельная сверка источника',rental_disabled:'Не настроены действующие условия аренды',active_bookings:'Есть действующие аренды или незавершённые заявки',valid_quotes:'Есть действующие расчёты стоимости',unsupported_geometry:'Геометрия расписания требует отдельной проверки'};
const ready=computed(()=>report.value?.can_activate===true&&confirmed.value&&reason.value.trim().length>0&&reason.value.trim().length<=1000);
function endpoint(value){const url=new URL(value,location.href);if(url.origin!==location.origin)throw new Error('Некорректный адрес');return url;}
async function audit(){
    if(props.disabled||loading.value||applying.value)return;
    request?.abort();const read=new AbortController();request=read;
    loading.value=true;report.value=null;confirmed.value=false;error.value='';
    try{
        const url=endpoint(props.auditEndpoint);url.searchParams.set('court_id',props.courtId);
        const response=await fetch(url,{credentials:'same-origin',cache:'no-store',redirect:'error',headers:{Accept:'application/json'},signal:read.signal});
        const data=await response.json();
        if(!response.ok)throw new Error(data.message||'Не удалось проверить расписание');
        if(String(data.venue_id)!==String(props.venueId)||String(data.court_id)!==String(props.courtId)||
            !/^[a-f0-9]{64}$/.test(data.version??'')||!Array.isArray(data.blockers)||typeof data.can_activate!=='boolean'||
            data.can_activate!==(data.blockers.length===0)||!data.coverage||!data.bookings||
            [...Object.values(data.coverage),...Object.values(data.bookings),data.valid_quotes,data.active_inquiries].some(n=>!Number.isSafeInteger(n)||n<0))throw new Error('Некорректный результат проверки');
        if(!read.signal.aborted)report.value=data;
    }catch(e){if(!read.signal.aborted)error.value=e.message;}
    finally{if(!read.signal.aborted)loading.value=false;}
}
async function activate(){
    if(!ready.value||props.disabled||applying.value)return;
    const version=report.value.version;applying.value=true;emit('lock',true);error.value='';
    try{
        const response=await fetch(endpoint(props.activateEndpoint),{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
            headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':props.csrf},
            body:JSON.stringify({court_id:props.courtId,version,reason:reason.value.trim(),confirmed:true})});
        const data=await response.json();
        if(!response.ok)throw new Error(data.message||'Не удалось включить новый режим');
        if(data.activated!==true||String(data.court_id)!==String(props.courtId))throw new Error('Результат не подтверждён');
        report.value=null;emit('changed');
    }catch(e){report.value=null;confirmed.value=false;error.value=e.message+'. Обновите расписание и повторите проверку, прежде чем отправлять команду снова.';}
    finally{applying.value=false;emit('lock',false);}
}
onBeforeUnmount(()=>request?.abort());
</script>
<template>
    <section class="legacy-occupancy-panel">
        <h3>Переход на подтверждаемую занятость</h3>
        <p>Сейчас зал использует прежний режим: открытое время без брони может считаться свободным. Новый режим потребует фактического подтверждения каждого интервала.</p>
        <button type="button" class="button secondary" :disabled="disabled||loading||applying" @click="audit">{{ loading?'Проверка…':report?'Повторить проверку':'Проверить возможность перехода' }}</button>
        <p v-if="error" role="alert">{{ error }}</p>
        <template v-if="report">
            <p><strong>Обзор на {{ report.from }} — {{ report.to }}</strong> · количество ячеек</p>
            <dl>
                <dt>В часы работы</dt><dd>{{ report.coverage.open }}</dd>
                <dt>Подтверждено свободными</dt><dd>{{ report.coverage.confirmed_free }}</dd>
                <dt>Отмечено занятыми вручную</dt><dd>{{ report.coverage.manual_booked }}</dd>
                <dt>Требуют уточнения</dt><dd>{{ report.coverage.will_be_unknown }}</dd>
                <dt>Прочие защищённые</dt><dd>{{ report.coverage.other }}</dd>
            </dl>
            <p><strong>Обязательства по всем будущим датам</strong></p>
            <dl>
                <dt>Подтверждённые аренды</dt><dd>{{ report.bookings.confirmed }}</dd>
                <dt>Удержания</dt><dd>{{ report.bookings.held }}</dd>
                <dt>Заявки и ожидание</dt><dd>{{ report.bookings.requested+report.bookings.pending }}</dd>
                <dt>Действующие неиспользованные расчёты</dt><dd>{{ report.valid_quotes }}</dd>
                <dt>Активные уточнения (сохраняются)</dt><dd>{{ report.active_inquiries }}</dd>
            </dl>
            <ul v-if="report.blockers.length">
                <li v-for="blocker in report.blockers" :key="blocker">{{ labels[blocker]||'Требуется дополнительная проверка' }}</li>
            </ul>
            <template v-else>
                <p>Переход односторонний. Не подтверждённое вручную время станет доступно только для уточнения, а не для прямой аренды. График, цены и история не изменятся.</p>
                <label>Причина перехода<textarea v-model="reason" :disabled="disabled||applying" maxlength="1000" rows="2"></textarea></label>
                <label><input v-model="confirmed" :disabled="disabled||applying" type="checkbox"> Понимаю последствия для всего зала и подтверждаю переход.</label>
                <button type="button" class="button primary" :disabled="!ready||disabled||applying" @click="activate">{{ applying?'Применение…':'Включить новый режим' }}</button>
            </template>
        </template>
    </section>
</template>
<style scoped>
.legacy-occupancy-panel{display:grid;gap:8px;padding:12px;border:1px solid var(--line);border-radius:8px}
.legacy-occupancy-panel h3,.legacy-occupancy-panel p{margin:0}
.legacy-occupancy-panel dl{display:grid;grid-template-columns:1fr auto;gap:4px 12px;margin:0}
.legacy-occupancy-panel dd{margin:0;font-variant-numeric:tabular-nums}
.legacy-occupancy-panel textarea{display:block;width:100%}
</style>
