import {sameOriginUrl,publicContactLink} from './inquiry-selection.js';

export function mountInquiryDrawer(dialog,bookingForm,trigger){
    const panel=dialog.querySelector('[data-schedule-inquiry]');
    const prepare=sameOriginUrl(bookingForm.dataset.preRequestPrepareUrl,location.href);
    const stage=sameOriginUrl(bookingForm.dataset.preRequestStageUrl,location.href);
    const store=sameOriginUrl(bookingForm.dataset.preRequestUrl,location.href);
    const csrf=bookingForm.querySelector('[name="_token"]')?.value;
    if(!panel||!prepare||!stage||!store||!csrf||typeof globalThis.crypto?.randomUUID!=='function')return null;
    const find=key=>panel.querySelector('[data-inquiry-'+key+']');
    const form=find('form'),note=form?.elements.namedItem('note');
    const send=find('send'),login=find('login'),back=find('back'),retry=find('retry'),result=find('result');
    const status=find('status'),selection=find('selection'),accountNote=find('account-note');
    const contacts=find('contacts'),manager=find('manager-name'),contactList=find('contact-list');
    if([form,note,send,login,back,retry,result,status,selection,accountNote,contacts,manager,contactList].some(x=>!x))return null;
    let active=false,busy=false,mode=null,controller=null,draft=null;
    let inactiveChildren=[];
    const setStatus=message=>{status.textContent=message;};
    function setBusy(value){
        busy=value;back.disabled=value;retry.disabled=value;
        send.disabled=value||!mode;login.disabled=value||mode!=='guest';
        note.readOnly=value||!!draft?.uncertain;
        panel.setAttribute('aria-busy',String(value));
    }
    function clearContacts(){
        contacts.hidden=true;manager.hidden=true;manager.textContent='';contactList.replaceChildren();
    }
    function renderContacts(data){
        clearContacts();
        const links=Array.isArray(data?.contacts)?data.contacts.map(publicContactLink).filter(Boolean):[];
        if(!links.length)return;
        if(typeof data.name==='string'&&data.name.trim()){manager.textContent=data.name;manager.hidden=false;}
        for(const contact of links){
            const link=document.createElement('a');link.className='button secondary';
            link.href=contact.href;link.textContent=contact.value;contactList.append(link);
        }
        contacts.hidden=false;
    }
    function setMode(value){
        mode=value;
        form.hidden=!mode;login.hidden=mode!=='guest';
        send.textContent=mode==='guest'?'Представиться и отправить вопрос':mode==='verify'?'Подтвердить аккаунт и отправить вопрос':'Отправить вопрос';
        accountNote.textContent=mode==='guest'?'Сначала сохраним вопрос, затем предложим войти или зарегистрироваться.':mode==='verify'?'Вопрос сохранится до подтверждения аккаунта и контакта.':'Ответ появится в переписке по уточнению.';
        setBusy(false);
    }
    async function readJson(response){
        let data;
        try{data=await response.json();}catch{throw new Error('Не удалось получить ответ сервера.');}
        if(!response.ok){
            const error=new Error(typeof data?.message==='string'?data.message:'Не удалось выполнить запрос.');
            error.status=response.status;throw error;
        }
        return data;
    }
    async function load(){
        if(!active||!draft||busy)return;
        controller?.abort();
        const current=new AbortController();controller=current;
        retry.hidden=true;setMode(null);clearContacts();setStatus('Проверяем выбранное время…');
        const url=new URL(prepare.href);
        for(const [key,value] of Object.entries(draft.payload))url.searchParams.set(key,value);
        try{
            const data=await readJson(await fetch(url,{headers:{Accept:'application/json'},cache:'no-store',credentials:'same-origin',redirect:'error',signal:current.signal}));
            if(!active||current.signal.aborted)return;
            if(!['guest','ready','verify'].includes(data.mode))throw new Error('Не удалось определить состояние аккаунта.');
            if(draft.uncertain&&draft.sentMode!==data.mode){
                setStatus('Состояние аккаунта изменилось после отправки. Проверьте раздел уточнений аренды перед повторным вопросом.');
                retry.hidden=false;return;
            }
            renderContacts(data.public_manager);setMode(data.mode);
            selection.textContent=[data.venue_name,data.court_name,draft.label].filter(x=>typeof x==='string'&&x.trim()).join(' · ');
            setStatus(draft.uncertain?'Результат предыдущей отправки неизвестен. Повторите тот же вопрос, не меняя текст.':'');
            note.focus();
        }catch(error){
            if(!active||current.signal.aborted)return;
            setStatus(error.message||'Не удалось проверить выбранное время.');retry.hidden=false;
        }
    }
    function close({force=false,restoreFocus=true}={}){
        if(!active)return true;
        if(busy&&!force)return false;
        controller?.abort();controller=null;
        if(draft&&!draft.receipt&&!draft.uncertain)draft.note=note.value;
        active=false;busy=false;mode=null;panel.hidden=true;
        dialog.classList.remove('has-inquiry-drawer');
        for(const [child,wasInert] of inactiveChildren)child.inert=wasInert;
        inactiveChildren=[];
        clearContacts();
        if(restoreFocus&&dialog.open)trigger.focus();
        return true;
    }
    function open(payload,label){
        if(active||busy)return false;
        const key=JSON.stringify(payload);
        if(!draft||draft.key!==key)draft={key,payload:{...payload},label,note:'',idempotency:crypto.randomUUID(),uncertain:false,receipt:null,sentMode:null,sentNext:null};
        active=true;panel.hidden=false;dialog.classList.add('has-inquiry-drawer');
        inactiveChildren=[...dialog.children].filter(child=>child!==panel).map(child=>[child,child.inert]);
        for(const [child] of inactiveChildren)child.inert=true;
        note.value=draft.note;selection.textContent=draft.label;
        result.hidden=true;result.removeAttribute('href');retry.hidden=true;clearContacts();
        setMode(null);
        back.focus();
        if(draft.receipt){
            result.href=draft.receipt;result.hidden=false;setStatus('Вопрос отправлен. Время не зарезервировано.');return true;
        }
        void load();return true;
    }
    back.addEventListener('click',()=>close());
    retry.addEventListener('click',()=>void load());
    form.addEventListener('submit',async event=>{
        event.preventDefault();
        if(!active||busy||!mode||!draft||draft.receipt||!form.reportValidity())return;
        const current=draft;
        const next=mode==='guest'?(event.submitter?.value==='login'?'login':'register'):'send';
        if(current.uncertain&&(current.sentMode!==mode||current.sentNext!==next)){
            setStatus('Повторите первоначальное действие, чтобы не создать другой запрос.');return;
        }
        current.note=note.value;current.sentMode=mode;current.sentNext=next;
        const body=new URLSearchParams({...current.payload,note:current.note,idempotency_key:current.idempotency,_token:csrf});
        const endpoint=mode==='ready'?store:stage;
        if(mode==='ready')body.set('inline_inquiry','1');
        else{
            body.set('viewer',mode);
            if(mode==='guest')body.set('next',next);
        }
        setBusy(true);setStatus(mode==='ready'?'Отправляем вопрос…':'Сохраняем вопрос…');
        try{
            const data=await readJson(await fetch(endpoint,{method:'POST',body,headers:{Accept:'application/json'},credentials:'same-origin',redirect:'error',cache:'no-store'}));
            const url=sameOriginUrl(data?.url,location.href);
            if(!url)throw new Error('Сервер не вернул безопасную ссылку. Проверьте результат перед повторной отправкой.');
            if(current.sentMode==='ready'){
                current.receipt=url.href;current.uncertain=false;
                if(!active||draft!==current)return;
                setMode(null);form.hidden=true;result.href=url.href;result.hidden=false;
                setStatus('Вопрос отправлен. Время не зарезервировано.');result.focus();
            }else{
                current.uncertain=false;
                if(active&&draft===current)location.assign(url.href);
            }
        }catch(error){
            current.uncertain=current.uncertain||!error.status||error.status>=500;
            if(!active||draft!==current)return;
            setStatus(current.uncertain?'Результат отправки неизвестен. Повторите то же действие, не меняя вопрос.':error.message||'Не удалось отправить вопрос.');
        }finally{
            if(active&&draft===current)setBusy(false);
        }
    });
    dialog.addEventListener('cancel',event=>{
        if(active){event.preventDefault();close();}
    });
    dialog.addEventListener('close',()=>close({force:true,restoreFocus:false}));
    return {open,close,isOpen:()=>active,isBusy:()=>busy};
}
