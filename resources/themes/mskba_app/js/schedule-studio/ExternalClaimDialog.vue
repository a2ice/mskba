<script setup>
import {ref,watch,nextTick} from 'vue';
const props=defineProps({open:Boolean,interval:{type:Object,default:null},channels:{type:Array,default:()=>[]},submitting:Boolean,error:{type:String,default:''}});
const emit=defineEmits(['back','submit']);
const modal=ref(null),channel=ref(''),comment=ref(''),attachment=ref(null);
watch(()=>props.open,async value=>{
    await nextTick();
    if(value&&!modal.value?.open)modal.value?.showModal();
    else if(!value&&modal.value?.open)modal.value.close();
});
watch(()=>props.interval?.key,()=>{channel.value='';comment.value='';attachment.value=null;if(modal.value){const field=modal.value.querySelector('input[type=file]');if(field)field.value='';}});
function back(){if(!props.submitting)emit('back');}
function submit(){if(!props.submitting&&props.interval)emit('submit',{channel:channel.value||null,comment:comment.value.trim()||null,attachment:attachment.value});}
</script>
<template>
    <dialog ref="modal" class="mskba-modal external-claim-dialog" aria-label="Это моя аренда" @cancel.prevent="back">
        <header class="mskba-modal__header"><h2>Это моя аренда</h2><button type="button" class="icon-button" aria-label="Закрыть" :disabled="submitting" @click="back"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6l-12 12M6 6l12 12"/></svg></button></header>
        <form @submit.prevent="submit">
            <div class="mskba-modal__body mskba-scroll external-claim-dialog__body">
                <div v-if="interval" class="external-claim-dialog__summary"><strong>{{ interval.venue }}</strong><span>{{ interval.court }}</span><span>{{ interval.date }} · {{ interval.time }}</span></div>
                <p v-if="interval?.ownBooking" class="muted">{{ interval.changesEvent ? 'Это ваша подтверждённая аренда. При привязке дата, время и зал мероприятия изменятся. Повторная оплата не требуется.' : 'Это ваша подтверждённая аренда. Повторная оплата не требуется.' }}</p>
                <p v-else-if="interval?.eventContext" class="muted">{{ interval.changesEvent ? 'После подтверждения аренды дата, время и зал мероприятия будут приведены в соответствие с выбранным интервалом. До подтверждения мероприятие не изменится.' : 'После подтверждения аренда будет привязана к этому мероприятию.' }}</p>
                <template v-if="!interval?.ownBooking">
                <label class="field-group">Где вы забронировали площадку?
                    <span class="select-control"><select v-model="channel" :disabled="submitting"><option value="">Не определено</option><option v-for="item in channels" :key="item.value" :value="item.value">{{ item.label }}</option></select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
                </label>
                <label class="field-group">Комментарий<textarea v-model="comment" rows="3" maxlength="4000" placeholder="Номер брони или другие подробности" :disabled="submitting"/></label>
                <label class="field-group">Подтверждающий документ<input type="file" accept="image/jpeg,image/png,application/pdf,text/plain" :disabled="submitting" @change="attachment=$event.target.files?.[0]||null"></label>
                <small class="muted">Все поля необязательны. При необходимости представитель MSKBA уточнит информацию в чате. Повторная оплата не требуется.</small>
                </template>
                <p v-if="error" role="alert" class="error">{{ error }}</p>
            </div>
            <footer class="mskba-modal__footer"><button type="button" class="button secondary" :disabled="submitting" @click="back">Назад</button><button type="submit" class="button primary" :disabled="submitting">{{ submitting?'Отправляем…':interval?.ownBooking?'Привязать':'Отправить заявку' }}</button></footer>
        </form>
    </dialog>
</template>
<style>
.external-claim-dialog{width:min(580px,calc(100vw - 24px))}
.external-claim-dialog form{min-height:0;gap:0;overflow:hidden}
.external-claim-dialog__body{display:grid;gap:14px;min-height:0;overflow-y:auto;padding:16px}
.external-claim-dialog__summary{display:grid;gap:4px;padding:12px;border:1px solid var(--line);border-radius:12px;background:var(--field)}
.external-claim-dialog textarea{min-height:80px}
.external-claim-dialog .mskba-modal__footer{display:flex;gap:8px;justify-content:space-between}
@media(max-width:640px){.external-claim-dialog .mskba-modal__footer>.button{flex:1;white-space:normal}}
</style>
