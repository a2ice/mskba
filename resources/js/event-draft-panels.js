// Interaction only; caller owns persistence, authorization, and publication.
export function mountEventDraftPanels(root,{saveSection,publish}){
    const panels=[...root.querySelectorAll('[data-draft-panel]')];
    const footer=root.querySelector('[data-draft-footer]');
    const publishButton=footer.querySelector('[data-draft-publish]');
    const globalError=footer.querySelector('[data-draft-global-error]');
    const controlSelector='input:not([type=hidden]),select,textarea,button[data-draft-error-field]';
    let busy=false, errorSerial=0;
    const scrollOptions=()=>({block:'start',behavior:window.matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth'});
    const errorKey=field=>field.dataset.draftErrorField||field.name||'';
    const controls=panel=>[...panel.querySelectorAll(controlSelector)].filter(el=>!el.disabled&&!el.closest('[hidden]'));
    const clearError=field=>{
        const id=field.dataset.draftErrorId;
        if(!id)return;
        document.getElementById(id)?.remove();
        const described=(field.getAttribute('aria-describedby')||'').split(/\s+/).filter(x=>x&&x!==id);
        if(described.length)field.setAttribute('aria-describedby',described.join(' '));else field.removeAttribute('aria-describedby');
        field.removeAttribute('aria-invalid');delete field.dataset.draftErrorId;
    };
    const showError=(field,message)=>{
        clearError(field);
        const error=document.createElement('small');error.className='error';error.id='event-draft-error-'+(++errorSerial);error.textContent=message;
        (field.closest('.field-group,.check-label,.quick-event-dialog__field')||field.parentElement).append(error);
        field.dataset.draftErrorId=error.id;
        field.setAttribute('aria-invalid','true');
        field.setAttribute('aria-describedby',[field.getAttribute('aria-describedby'),error.id].filter(Boolean).join(' '));
    };
    const syncError=panel=>{panel.querySelector('[data-draft-panel-error]').hidden=!panel.querySelector('[data-draft-error-id]');};
    const saved=(panel,yes)=>{panel.querySelector('[data-draft-saved]').hidden=!yes;};
    const requestError=(panel,message='')=>{const node=panel.querySelector('[data-draft-request-error]');node.textContent=message;node.hidden=!message;};
    const globalMessage=(message='')=>{globalError.textContent=message;globalError.hidden=!message;};
    const reveal=(panel,field)=>{
        panel.open=true;
        requestAnimationFrame(()=>{
            if(field){field.focus({preventScroll:true});field.scrollIntoView(scrollOptions());}
            else panel.scrollIntoView(scrollOptions());
        });
    };
    const validate=(panel,forPublication=false)=>{
        for(const field of controls(panel)){
            if(!field.checkValidity()||(forPublication&&field.dataset.publishRequired!==undefined&&!field.value.trim())){
                showError(field,field.validationMessage||'Заполните это поле для публикации.');
            }else if(field.dataset.draftErrorId)clearError(field);
        }
        syncError(panel);
        return panel.querySelector('[data-draft-error-id]');
    };
    function displayServerErrors(errors={}){
        let first=null;
        for(const panel of panels){
            for(const field of controls(panel)){
                const key=errorKey(field).replace(/\[\]$/,'');
                const message=key&&(errors[key]||Object.entries(errors).find(([name])=>name.startsWith(key+'.'))?.[1]);if(!message)continue;
                showError(field,Array.isArray(message)?message[0]:message);saved(panel,false);first??={panel,field};
            }
            syncError(panel);
        }
        if(first)reveal(first.panel,first.field);
        else globalMessage('Не удалось сохранить данные. Проверьте форму и повторите попытку.');
        return Boolean(first);
    }
    function setBusy(value){
        busy=value;
        root.setAttribute('aria-busy',String(value));
        for(const button of root.querySelectorAll('[data-draft-apply],[data-draft-publish]'))button.disabled=value;
        for(const panel of panels)panel.querySelector('.event-draft-panel__body').inert=value;
    }
    for(const [index,panel] of panels.entries()){
        const dirty=event=>{
            const field=event.target;
            if(!field.matches?.('input,select,textarea'))return;
            clearError(field);
            for(const visible of controls(panel))if(errorKey(visible)===field.name)clearError(visible);
            syncError(panel);saved(panel,false);requestError(panel);
            if(panel.dataset.draftPanel==='schedule'){const rental=panels.find(p=>p.dataset.draftPanel==='rental');if(rental)saved(rental,false);}
            if(field.name==='max_participants'){const pricing=panels.find(p=>p.dataset.draftPanel==='pricing');if(pricing&&root.querySelector('[name=is_paid]')?.value==='1'&&root.querySelector('[name=participant_cost_auto]')?.value==='1')saved(pricing,false);}
        };
        panel.addEventListener('input',dirty);panel.addEventListener('change',dirty);
        panel.querySelector('[data-draft-apply]').addEventListener('click',async()=>{
            if(busy)return;
            requestError(panel);
            const invalid=validate(panel);
            if(invalid){saved(panel,false);reveal(panel,invalid);return;}
            try{
                const pending=saveSection(panel);
                setBusy(true);
                const result=await pending;
                if(result?.errors){setBusy(false);displayServerErrors(result.errors);return;}
                for(const key of (result?.invalidated||[])){const other=panels.find(p=>p.dataset.draftPanel===key);if(other)saved(other,false);}
                if(result?.summary!==undefined)panel.querySelector('[data-draft-summary]').textContent=result.summary;
                saved(panel,true);panel.open=false;
                const next=panels[index+1];
                if(next)reveal(next);else requestAnimationFrame(()=>{publishButton.focus({preventScroll:true});footer.scrollIntoView(scrollOptions());});
            }catch{requestError(panel,'Не удалось сохранить данные. Повторите попытку.');}
            finally{setBusy(false);}
        });
    }
    publishButton.addEventListener('click',async()=>{
        if(busy)return;globalMessage();
        let first=null;
        for(const panel of panels){const field=validate(panel,true);if(field){saved(panel,false);first??={panel,field};}}
        if(first){reveal(first.panel,first.field);return;}
        try{const pending=publish(panels);setBusy(true);const result=await pending;if(result?.errors){setBusy(false);displayServerErrors(result.errors);}}
        catch{globalMessage('Не удалось опубликовать мероприятие. Повторите попытку.');}
        finally{setBusy(false);}
    });
}
