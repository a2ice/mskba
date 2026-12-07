const pendingRequests=new WeakMap();
// Reusable stage-and-resume adapter. The server owns the action and authorization.
export async function stageContextualAction(pane, payload) {
    const target=new URL(pane.dataset.contextualActionUrl, location.href);
    if(target.origin!==location.origin||!['http:','https:'].includes(target.protocol)||target.username||target.password||target.hash)throw new Error('Недоступный адрес действия.');
    const fingerprint=JSON.stringify(payload);
    const previous=pendingRequests.get(pane);
    const requestId=previous?.fingerprint===fingerprint?previous.requestId:crypto.randomUUID();
    pendingRequests.set(pane,{fingerprint,requestId});
    const response=await fetch(target,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
        headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content||''},
        body:JSON.stringify({...payload,client_request_id:requestId})});
    const data=await response.json().catch(()=>({}));
    if(!response.ok)throw new Error(Object.values(data.errors||{}).flat()[0]||data.message||'Не удалось сохранить действие.');
    const next=new URL(data.url,location.href);
    if(next.origin!==location.origin||next.username||next.password||!next.pathname.startsWith('/contextual-action/'))throw new Error('Некорректный адрес продолжения.');
    pendingRequests.delete(pane);
    location.assign(next.href);
}

for(const root of document.querySelectorAll('[data-contextual-onboarding]')){
    const panels=[...root.querySelectorAll('[data-contextual-step]')];
    root.addEventListener('click',event=>{
        const link=event.target.closest('[data-contextual-go]');
        if(!link||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
        const panel=panels.find(p=>p.dataset.contextualStep===link.dataset.contextualGo);
        if(!panel)return;
        event.preventDefault();
        for(const item of panels)item.hidden=item!==panel;
        history.replaceState(null,'',link.href);
        panel.querySelector('input:not([type="hidden"]), a, button')?.focus();
    });
    const automatic=root.querySelector('[data-contextual-auto-submit]');
    if(automatic)queueMicrotask(()=>{if(automatic.isConnected&&!automatic.dataset.submitted){automatic.dataset.submitted='1';automatic.requestSubmit();}});
}
