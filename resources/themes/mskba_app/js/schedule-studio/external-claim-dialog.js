import {createApp,h,shallowReactive} from 'vue';
import ExternalClaimDialog from './ExternalClaimDialog.vue';
import {sameOriginUrl} from './inquiry-selection.js';


export function mountExternalClaimDialog(parent,form){
    const endpoint=sameOriginUrl(form.dataset.externalClaimUrl,location.href);
    if(!endpoint)return null;
    let channels=[];
    try{channels=Object.entries(JSON.parse(form.dataset.externalClaimChannels||'{}')).filter(([value,label])=>typeof value==='string'&&typeof label==='string').map(([value,label])=>({value,label}));}catch{}
    const host=document.createElement('div');parent.append(host);
    const state=shallowReactive({open:false,interval:null,submitting:false,error:''});
    let payload=null,key=null,lastForm=null,lastIdentity=null;
    const app=createApp({setup(){return ()=>h(ExternalClaimDialog,{
        ...state,channels,onBack:close,onSubmit:submit,
    });}});
    app.mount(host);
    function close(){if(!state.submitting){state.open=false;state.error='';}}
    function open(next,labels){
        if(state.submitting)return;
        const eventContext=form.dataset.externalClaimEvent==='1';
        const version=eventContext?form.querySelector('[name="expected_version"]')?.value:null;
        const identity=JSON.stringify([next,version]);
        if(identity!==lastIdentity){key=crypto.randomUUID();lastForm=null;lastIdentity=identity;}
        payload={...next};
        if(eventContext){
            payload.event_version=version;
            payload.adopt_schedule='1';
        }
        const start=next.starts_at.slice(11);
        const end=Number(start.slice(0,2))*60+Number(start.slice(3))+next.duration_minutes;
        const clock=n=>String(Math.floor(n/60)).padStart(2,'0')+':'+String(n%60).padStart(2,'0');
        state.interval={...labels,date:next.date,time:start+'–'+clock(end),key:identity,eventContext,ownBooking:!!next.own_booking};
        if(eventContext){
            const finish=new Date(next.starts_at+'Z');finish.setUTCMinutes(finish.getUTCMinutes()+next.duration_minutes);
            state.interval.changesEvent=String(parent.dataset.originalCourt)!==String(next.venue_court_id)
                ||parent.dataset.originalDate+'T'+parent.dataset.originalTime!==next.starts_at
                ||parent.dataset.originalEnd!==finish.toISOString().slice(0,16)
                ||parent.dataset.originalScope!==next.scope;
        }
        state.error='';state.open=true;
    }
    async function submit(values){
        if(state.submitting||!payload)return;
        if(lastForm&&(lastForm.channel!==values.channel||lastForm.comment!==values.comment||lastForm.attachment!==values.attachment))key=crypto.randomUUID();
        lastForm=values;
        const data=new FormData();
        for(const [name,value] of Object.entries({...payload,idempotency_key:key,...values}))if(value!==null&&value!==undefined)data.append(name,value);
        const token=form.querySelector('input[name="_token"]')?.value;
        if(token)data.append('_token',token);
        state.error='';state.submitting=true;
        try{
            const result=await fetch(endpoint.href,{method:'POST',credentials:'same-origin',headers:{Accept:'application/json'},body:data,cache:'no-store'});
            const json=await result.json().catch(()=>({}));
            if(!result.ok)throw Error(json.message||'Не удалось отправить заявку. Проверьте авторизацию и повторите попытку.');
            const target=sameOriginUrl(form.dataset.externalClaimEvent==='1'?json.event_url:json.conversation_url,location.href);
            if(!target)throw Error('Заявка сохранена, но ссылка на диалог недоступна. Повторите отправку без изменения данных.');
            state.open=false;location.assign(target.href);
        }catch(error){state.error=error.message||'Не удалось отправить заявку.';}
        finally{state.submitting=false;}
    }
    return {open,close,isOpen:()=>state.open};
}
