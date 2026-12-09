<script setup>
import {ref,useId,onMounted,onBeforeUnmount,watch} from 'vue';
import {mountModalHelpTooltip} from '../../../../js/components/modal-help-tooltip.js';
const props=defineProps({lines:{type:Array,required:true}});
const trigger=ref(null),id=useId();
let control=null,bubble=null;
const update=()=>{if(bubble)bubble.textContent=props.lines.join('\n');};
onMounted(()=>{
    const dialog=trigger.value?.closest('dialog');
    if(!dialog)return;
    bubble=document.createElement('div');bubble.id=id;bubble.className='schedule-price-tooltip';bubble.setAttribute('role','tooltip');bubble.hidden=true;update();
    control=mountModalHelpTooltip(dialog,trigger.value,bubble,{clipSelector:'.schedule-studio__scroll, .schedule-studio__selection-info'});
});
watch(()=>props.lines,update);
onBeforeUnmount(()=>control?.destroy());
</script>
<template>
    <button ref="trigger" class="schedule-price-info schedule-slot-info" type="button" :aria-describedby="id" :aria-label="lines.join(', ')" :title="lines.join('\n')" aria-expanded="false" @click.stop>
        <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="6.5"/><path d="M8 7v4M8 5h.01"/></svg>
    </button>
</template>
