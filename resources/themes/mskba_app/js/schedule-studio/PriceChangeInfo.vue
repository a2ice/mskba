<script setup>
import { ref, useId, onMounted, onBeforeUnmount, watch } from 'vue';
import { mountModalHelpTooltip } from '../../../../js/components/modal-help-tooltip.js';

const props=defineProps({before:{type:String,required:true},after:{type:String,required:true}});
const trigger=ref(null), id=useId();
let control=null,bubble=null;
function update(){
    if(!bubble)return;
    bubble.textContent='Цена изменилась\nБыло: '+props.before+'\nСтало: '+props.after;
}
onMounted(()=>{
    const dialog=trigger.value?.closest('dialog');
    if(!dialog)return;
    bubble=document.createElement('div');
    bubble.id=id;
    bubble.className='schedule-price-tooltip';
    bubble.setAttribute('role','tooltip');
    bubble.hidden=true;
    update();
    control=mountModalHelpTooltip(dialog,trigger.value,bubble,{clipSelector:'.schedule-studio__scroll, .schedule-studio__selection-info'});
});
watch(()=>[props.before,props.after],update);
onBeforeUnmount(()=>control?.destroy());
</script>
<template>
    <button ref="trigger" class="schedule-price-info" type="button" :aria-describedby="id" aria-label="Цена изменилась" aria-expanded="false" @click.stop>
        <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="6.5"/><path d="M8 7v4M8 5h.01"/></svg>
    </button>
</template>
<style>
.schedule-price-info{display:inline-flex;align-items:center;justify-content:center;flex:none;width:22px;height:26px;padding:2px;border:0;background:transparent;color:var(--accent,#b45309);cursor:help;vertical-align:middle}
.schedule-price-info svg{width:15px;height:15px;fill:none;stroke:currentColor;stroke-width:1.5;stroke-linecap:round}
.schedule-price-info:focus-visible{outline:2px solid currentColor;outline-offset:-1px;border-radius:4px}
.schedule-price-tooltip{position:absolute;z-index:120;box-sizing:border-box;width:max-content;max-width:min(270px,calc(100% - 24px));margin:0;padding:9px 12px;border:1px solid var(--line,#dce3ea);border-radius:8px;background:var(--surface-raised,var(--surface,#fff));color:var(--text,#202830);font-size:12px;line-height:1.5;white-space:pre-line;box-shadow:0 7px 24px #0003;pointer-events:none}
.schedule-price-tooltip[hidden]{display:none}
</style>
