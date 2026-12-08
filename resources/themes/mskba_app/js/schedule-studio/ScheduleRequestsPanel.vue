<script setup>
import {computed, onBeforeUnmount, onMounted, ref, shallowRef, watch} from 'vue';
import {loadRequestContext} from './request-context.js';
import {bookingActions, createBookingDrawerClient} from './booking-actions.js';

const props=defineProps({endpoint:{type:String,required:true},context:{type:Object,required:true},csrf:String});
const emit=defineEmits(['changed','lock']);
const context=shallowRef(null),selected=shallowRef(null),details=shallowRef(null),messages=ref([]);
const loading=ref(false),chatLoading=ref(false),busy=ref(false),error=ref(''),notice=ref('');
const confirming=ref(null),reason=ref(''),message=ref(''),chatOpen=ref(false),hasMore=ref(false);
const pending=shallowRef(null),retryReady=ref(false),terminal=ref(false);
let controller=null,chatController=null,client=null,disposed=false;
const locked=computed(()=>busy.value||pending.value!==null);
watch(locked,value=>emit('lock',value),{flush:'sync'});
const baseUrl=()=>window.location.href;
const clock=minute=>String(Math.floor(minute/60)).padStart(2,'0')+':'+String(minute%60).padStart(2,'0');
const fmt=value=>value&&context.value?.timezone?new Intl.DateTimeFormat('ru-RU',{timeZone:context.value.timezone,day:'numeric',month:'short',hour:'2-digit',minute:'2-digit'}).format(new Date(value)):'—';
const interval=row=>fmt(row.starts_at)+' — '+fmt(row.ends_at);
const scopes={whole:'Весь зал',half_a:'Половина A',half_b:'Половина B'};
const amount=computed(()=>{
    const payment=details.value?.payment;
    if(!Number.isSafeInteger(payment?.amount_minor)||!/^[A-Z]{3}$/.test(payment?.currency||''))return null;
    const formatter=new Intl.NumberFormat('ru-RU',{style:'currency',currency:payment.currency});
    return formatter.format(payment.amount_minor/10**formatter.resolvedOptions().maximumFractionDigits);
});
const actions=computed(()=>bookingActions(details.value,{manager:selected.value?.manager===true&&!terminal.value}).map(action=>({
    ...action, fallback:selected.value?.fallback_actions?.[action.action],
    allowed:action.allowed&&!!selected.value?.urls.actions?.[action.action],
})));
function newClient(row){return createBookingDrawerClient({bookingId:row.booking_id,urls:row.urls,csrf:props.csrf,baseUrl:baseUrl()});}
function clearDetail(){chatController?.abort();selected.value=null;details.value=null;client=null;messages.value=[];chatOpen.value=false;chatLoading.value=false;hasMore.value=false;terminal.value=false;confirming.value=null;reason.value='';message.value='';}
async function fetchContext(signal){return loadRequestContext({endpoint:props.endpoint,expected:props.context,baseUrl:baseUrl(),signal});}
function invalidateAccess(){context.value=null;clearDetail();pending.value=null;retryReady.value=false;}
async function loadList(){
    if(locked.value)return;
    controller?.abort();const read=new AbortController();controller=read;
    loading.value=true;error.value='';notice.value='';clearDetail();
    try{const result=await fetchContext(read.signal);if(!read.signal.aborted&&!disposed)context.value=result;}
    catch(e){if(!read.signal.aborted){context.value=null;error.value=e.message;}}
    finally{if(!read.signal.aborted)loading.value=false;}
}
async function choose(row){
    if(locked.value)return;
    controller?.abort();const read=new AbortController();controller=read;
    clearDetail();selected.value=row;loading.value=true;error.value='';notice.value='';
    try{
        client=newClient(row);const result=await client.load({signal:read.signal});
        if(!read.signal.aborted&&!disposed)details.value=result;
    }catch(e){if(!read.signal.aborted){clearDetail();if(e.status===403)context.value=null;error.value=e.message;}}
    finally{if(!read.signal.aborted)loading.value=false;}
}
function back(){if(locked.value)return;controller?.abort();clearDetail();loading.value=false;error.value='';notice.value='';}
async function reloadSelected(){
    if(!selected.value)return;
    const old=selected.value, read=new AbortController();controller?.abort();controller=read;
    const fresh=await fetchContext(read.signal);
    if(disposed||read.signal.aborted)throw new Error('Контекст изменился');
    const row=fresh.bookings.find(item=>item.booking_id===old.booking_id);
    // A terminal booking may disappear from the active list. Recheck its
    // individual status, but never keep old management/write capabilities.
    const next= row || {...old,manager:false,can_write_conversation:false,fallback_actions:{},urls:{status:old.urls.status,actions:{},conversation:null}};
    const nextClient=newClient(next), result=await nextClient.load({signal:read.signal});
    if(disposed||read.signal.aborted)throw new Error('Контекст изменился');
    context.value=fresh;selected.value=next;details.value=result;client=nextClient;terminal.value=!row;
    if(!next.urls.conversation){chatOpen.value=false;messages.value=[];}
    return result;
}
async function reloadDetails(){
    if(locked.value||loading.value||!selected.value)return;
    loading.value=true;error.value='';confirming.value=null;
    try{await reloadSelected();}
    catch(e){invalidateAccess();error.value=e.message;}
    finally{loading.value=false;}
}
function begin(action){if(!locked.value&&action.allowed){confirming.value=action;reason.value='';error.value='';}}
async function submitAction(){
    if(locked.value||!confirming.value||!details.value)return;
    try{
        const command=client.prepare(details.value,confirming.value.action,{manager:selected.value.manager,reason:reason.value});
        confirming.value=null;
        await execute({kind:'action',client,command,url:selected.value.urls.actions[command.action]});
    }catch(e){error.value=e.message;}
}
async function execute(operation){
    busy.value=true;error.value='';retryReady.value=false;
    try{
        if(operation.kind==='action'){
            const result=await operation.client.execute(operation.command);
            if(disposed)return;
            details.value=result;pending.value=null;notice.value='Статус аренды обновлён';
            // Refresh capabilities after lifecycle transition (accept -> confirm)
            // before allowing another command. The returned state alone is not
            // a new server-issued URL descriptor.
            try{await reloadSelected();}catch(e){invalidateAccess();error.value='Статус изменён. Не удалось обновить список: '+e.message;}
            emit('changed');
        }else{
            await operation.client.sendMessage(operation.command);
            if(disposed)return;
            pending.value=null;message.value='';notice.value='Сообщение отправлено';
            try{await refreshChat();}catch(e){error.value='Сообщение отправлено. '+e.message;}
        }
    }catch(e){
        if(disposed)return;
        error.value=e.message;
        if(e.uncertain){
            pending.value=operation;
            notice.value='Результат не подтверждён. Сначала проверьте состояние; новый запрос не отправляется автоматически.';
        }else{
            pending.value=null;
            if(operation.kind==='action'){
                try{await reloadSelected();}catch{invalidateAccess();}
                emit('changed');
            }else if(e.status===403){invalidateAccess();}
        }
    }finally{busy.value=false;}
}
async function reconcile(){
    if(busy.value||!pending.value)return;
    const operation=pending.value;busy.value=true;error.value='';retryReady.value=false;
    try{
        const result=await reloadSelected();
        if(operation.kind==='action'){
            if(result.version!==operation.command.body.version){
                pending.value=null;notice.value='Получено новое состояние аренды. Проверьте результат.';emit('changed');
            }else if(selected.value?.urls.actions?.[operation.command.action]===operation.url
                && actions.value.some(a=>a.action===operation.command.action&&a.allowed)){
                retryReady.value=true;notice.value='Версия не изменилась. Можно повторить именно исходную операцию.';
            }else{
                notice.value='Повтор сейчас недоступен. Проверьте аренду в штатной карточке.';
            }
        }else if(selected.value?.urls.conversation?.index){
            await refreshChat();
            if(messages.value.some(m=>m.client_id===operation.command.client_id)){
                pending.value=null;message.value='';notice.value='Сообщение найдено в переписке.';
            }else if(selected.value.can_write_conversation&&selected.value.urls.conversation.store===operation.url){
                retryReady.value=true;notice.value='Сообщение не найдено. Можно повторить отправку с тем же идентификатором.';
            }else{notice.value='Повтор сейчас недоступен.';}
        }else{notice.value='Переписка сейчас недоступна.';}
    }catch(e){error.value=e.message;if(e.status===403){invalidateAccess();notice.value='Доступ изменился. Уточните результат в штатном разделе аренды.';}}
    finally{busy.value=false;}
}
function abandonPending(){if(busy.value)return;pending.value=null;retryReady.value=false;context.value=null;clearDetail();notice.value='Результат не подтверждён. Перед новой операцией проверьте аренду в штатном разделе.';}
function retryPending(){if(!busy.value&&retryReady.value&&pending.value)void execute(pending.value);}
async function refreshChat({older=false}={}){
    if(!client||!selected.value?.urls.conversation?.index)return;
    chatController?.abort();const read=new AbortController();chatController=read;
    chatLoading.value=true;
    try{
        const beforeId=older?messages.value[0]?.id:undefined;
        const result=await client.loadConversation({signal:read.signal,beforeId});
        if(read.signal.aborted||disposed)return;
        const rows=older?[...result.messages,...messages.value]:result.messages;
        messages.value=[...new Map(rows.map(row=>[row.message_id,row])).values()];
        hasMore.value=result.has_more===true;chatOpen.value=true;
    }catch(e){if(!read.signal.aborted){if(e.status===403){messages.value=[];chatOpen.value=false;}throw e;}}
    finally{if(!read.signal.aborted)chatLoading.value=false;}
}
async function openChat(older=false){if(locked.value||chatLoading.value)return;error.value='';try{await refreshChat({older});}catch(e){error.value=e.message;}}
async function send(){
    if(locked.value||chatLoading.value||!chatOpen.value)return;
    try{const command=client.prepareMessage(message.value,{canWrite:selected.value?.can_write_conversation===true});
        await execute({kind:'message',client,command,url:selected.value.urls.conversation.store});}
    catch(e){error.value=e.message;}
}
onMounted(loadList);
onBeforeUnmount(()=>{disposed=true;controller?.abort();chatController?.abort();emit('lock',false);});
</script>

<template>
    <section class="schedule-requests-panel">
        <p class="muted">{{ props.context.date }} · {{ clock(props.context.start) }}–{{ clock(props.context.end) }}</p>
        <p v-if="error" role="alert" class="management-studio__error">{{ error }}</p>
        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="loading" role="status">Загрузка заявок…</p>
        <template v-if="pending">
            <button type="button" class="button secondary" :disabled="busy" @click="reconcile">Проверить результат</button>
            <button v-if="retryReady" type="button" class="button primary" :disabled="busy" @click="retryPending">Повторить исходную операцию</button>
            <button type="button" class="button secondary" :disabled="busy" @click="abandonPending">Закрыть без подтверждения результата</button>
        </template>
        <template v-if="!selected">
            <div class="schedule-requests-panel__heading"><strong>Аренды и заявки</strong><button type="button" class="button secondary" :disabled="loading||locked" @click="loadList">↻</button></div>
            <template v-if="context">
                <button v-for="row in context.bookings" :key="row.booking_id" type="button" class="schedule-requests-panel__record" :disabled="loading||locked" @click="choose(row)">
                    <strong>{{ row.status_label }}</strong><span>{{ interval(row) }}</span><small>{{ scopes[row.scope]||'Аренда' }} · {{ row.court_id?'Зал № '+row.court_id:'Площадка' }}</small>
                </button>
                <p v-if="!context.bookings.length" class="muted">Нет доступных для просмотра аренд и заявок.</p>
                <strong>Предзаявки и уточнения</strong>
                <a v-for="row in context.inquiries" :key="row.inquiry_id" class="schedule-requests-panel__record" :href="row.details_url"><strong>Предзаявка</strong><span>{{ interval(row) }}</span><small>Открыть существующий диалог</small></a>
                <p v-if="!context.inquiries.length" class="muted">Нет активных предзаявок в выбранном интервале.</p>
            </template>
        </template>
        <template v-else>
            <div class="schedule-requests-panel__heading"><button type="button" class="button secondary" :disabled="locked" @click="back">← К списку</button><button type="button" class="button secondary" :disabled="loading||locked" @click="reloadDetails">↻</button></div>
            <template v-if="details">
                <strong>{{ details.status_label }}</strong>
                <small class="muted">Канал аренды: {{ selected.channel==='mskba'?'MSKBA':'Не определён' }}</small>
                <span>{{ interval(details) }}</span>
                <span v-if="details.requester?.name">Арендатор: {{ details.requester.name }}</span>
                <span v-if="amount">Согласованная стоимость: {{ amount }}</span>
                <span v-if="details.effective_protection_until">Резерв до {{ fmt(details.effective_protection_until) }}</span>
                <span v-if="details.status_reason">{{ details.status_reason }}</span>
                <p v-if="terminal" class="muted">Аренда больше не находится в списке активных заявок.</p>
                <a :href="selected.details_url">Открыть полную карточку аренды</a>
                <template v-if="!confirming">
                    <template v-for="action in actions" :key="action.action">
                        <a v-if="action.fallback" :href="selected.details_url">{{ action.label }} — в карточке аренды</a>
                        <button v-else type="button" class="button secondary" :disabled="!action.allowed||locked||loading" @click="begin(action)">{{ action.label }}</button>
                        <small v-if="action.fallback||!action.allowed" class="muted">{{ action.fallback||action.reason||'Обновите заявку' }}</small>
                    </template>
                </template>
                <div v-else class="schedule-requests-panel__confirm">
                    <strong>{{ confirming.label }}?</strong>
                    <p v-if="confirming.warning">{{ confirming.warning }}</p>
                    <label v-if="confirming.destructive">Причина<textarea v-model="reason" maxlength="2000" rows="3"></textarea></label>
                    <button type="button" class="button primary" :disabled="locked||loading||(confirming.destructive&&!reason.trim())" @click="submitAction">Подтвердить действие</button>
                    <button type="button" class="button secondary" :disabled="locked" @click="confirming=null">Назад</button>
                </div>
                <template v-if="selected.urls.conversation?.index">
                    <button type="button" class="button secondary" :disabled="locked||chatLoading||loading" @click="openChat()">{{ chatOpen?'Обновить диалог':'Уточнить / Диалог' }}</button>
                    <template v-if="chatOpen">
                        <button v-if="hasMore" type="button" class="button secondary" :disabled="locked||chatLoading" @click="openChat(true)">Ранее</button>
                        <p v-if="!messages.length" class="muted">Сообщений пока нет.</p>
                        <div v-for="row in messages" :key="row.message_id" class="schedule-requests-panel__message">
                            <small>{{ row.author||'MSKBA' }} · {{ fmt(row.created_at) }}</small>
                            <span v-if="row.body">{{ row.body }}</span>
                            <a v-if="row.attachment||row.invoice" :href="selected.details_url">Вложение / подробности в карточке</a>
                        </div>
                        <template v-if="selected.can_write_conversation">
                            <label>Сообщение<textarea v-model="message" rows="3" maxlength="4000" :disabled="locked"></textarea></label>
                            <button type="button" class="button primary" :disabled="locked||chatLoading||!message.trim()" @click="send">Отправить</button>
                        </template>
                        <p v-else class="muted">Переписка доступна только для чтения.</p>
                    </template>
                </template>
            </template>
        </template>
    </section>
</template>
<style>
.schedule-requests-panel{display:grid;gap:8px;min-width:0}.schedule-requests-panel p{margin:0}.schedule-requests-panel__heading{display:flex;align-items:center;justify-content:space-between;gap:6px}.schedule-requests-panel__record,.schedule-requests-panel__message,.schedule-requests-panel__confirm{display:grid;gap:5px;text-align:left;border:1px solid var(--line);border-radius:8px;padding:8px;background:var(--surface);color:var(--text);min-width:0;overflow-wrap:anywhere}.schedule-requests-panel__record small,.schedule-requests-panel__message small{color:var(--muted)}.schedule-requests-panel__message span{white-space:pre-wrap}.schedule-requests-panel textarea{width:100%;min-width:0;border:1px solid var(--line);border-radius:8px;padding:8px;background:var(--field,var(--surface));color:var(--text);font:inherit}.schedule-requests-panel label{display:grid;gap:4px}.schedule-requests-panel .button{white-space:normal;min-width:0}
</style>
