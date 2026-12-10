export function initInvitationComposer(root) {
    const tabs = [...root.querySelectorAll('[data-invite-tab]')];
    const panels = [...root.querySelectorAll('[data-invite-panel]')];
    const active = () => panels.find(panel => !panel.hidden);
    function select(mode, focus = false) {
        const previous = active();
        const next = panels.find(panel => panel.dataset.invitePanel === mode);
        if (!next) return;
        if (previous && previous !== next && !root.querySelector('[role=tablist]').hidden) {
            const from = previous.querySelector('[name="expiry_unit"]'), to = next.querySelector('[name="expiry_unit"]');
            const amount = previous.querySelector('[name="days"]'), target = next.querySelector('[name="days"]');
            to.value = from.value;
            target.value = amount.value;
            to.dispatchEvent(new Event('change', {bubbles:true}));
        }
        for (const panel of panels) panel.hidden = panel !== next;
        for (const tab of tabs) {
            const selected = tab.dataset.inviteTab === mode;
            tab.setAttribute('aria-selected', String(selected));
            tab.tabIndex = selected ? 0 : -1;
            if (selected && focus) tab.focus();
        }
    }
    for (const tab of tabs) {
        tab.addEventListener('click', () => select(tab.dataset.inviteTab));
        tab.addEventListener('keydown', event => {
            if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
            event.preventDefault();
            const index = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length-1 : (tabs.indexOf(tab)+1)%tabs.length;
            select(tabs[index].dataset.inviteTab, true);
        });
    }
    const showLink = () => {if (location.hash === '#create-invite-link') select('link');};
    document.addEventListener('click', event => {
        if (event.target.closest('a[href="#create-invite-link"]')) select('link');
    });
    window.addEventListener('hashchange', showLink);
    select(tabs.find(tab => tab.getAttribute('aria-selected') === 'true')?.dataset.inviteTab || 'user');
    root.querySelector('[role=tablist]').hidden = false;
    showLink();
}

async function detailFragment(url, signal) {
    const target = new URL(url, location.href);
    if (target.origin !== location.origin) throw Error('Недоступная ссылка.');
    target.searchParams.set('detail_fragment','1');
    const response = await fetch(target,{credentials:'same-origin',cache:'no-store',signal,headers:{Accept:'text/html','X-Requested-With':'XMLHttpRequest'}});
    if (!response.ok) throw Error('Не удалось загрузить приглашение.');
    const doc = new DOMParser().parseFromString(await response.text(),'text/html');
    const detail = doc.querySelector('[data-invitation-detail-content]');
    if (!detail || new URL(detail.dataset.detailUrl, location.href).pathname !== target.pathname) throw Error('Приглашение недоступно.');
    return document.importNode(detail,true);
}

export function initInvitationDetails(doc = document) {
    let controller, busy = false, opener = null;
    const dialog = doc.querySelector('[data-invitation-details-dialog]');
    const body = dialog?.querySelector('[data-invitation-details-body]');
    async function open(link) {
        controller?.abort();
        const request = new AbortController();
        controller = request;
        opener = link;
        body.textContent = 'Загружаем приглашение…';
        if (!dialog.open) dialog.showModal();
        try {
            const detail = await detailFragment(link.href,request.signal);
            if (!request.signal.aborted && dialog.open) body.replaceChildren(detail);
        } catch (error) {
            if (request.signal.aborted) return;
            const message = doc.createElement('p');
            message.setAttribute('role','alert');message.textContent=error.message;
            const retry = doc.createElement('button');retry.type='button';retry.className='button secondary';retry.textContent='Повторить';
            retry.addEventListener('click',()=>void open(link));
            body.replaceChildren(message,retry);
        }
    }
    dialog?.addEventListener('close',()=>{controller?.abort();opener?.focus({preventScroll:true});});
    dialog?.addEventListener('cancel',event=>{if(busy)event.preventDefault();});
    doc.addEventListener('click',event=>{
        if(event.target.closest('[data-invitation-details-close]')){if(!busy)dialog?.close();return;}
        const link=event.target.closest('a[data-invitation-details-open]');
        if(!dialog||!link||event.defaultPrevented||event.metaKey||event.ctrlKey||event.shiftKey||event.altKey||event.button>0)return;
        event.preventDefault();if(!busy)void open(link);
    });
    doc.addEventListener('submit',async event=>{
        const form=event.target.closest('[data-invitation-revoke]');
        if(!form)return;
        event.preventDefault();
        if(busy)return;
        const detail=form.closest('[data-invitation-detail-content]');
        const button=form.querySelector('button[value="revoke"]');
        const error=form.querySelector('[data-invitation-revoke-error]');
        const close=dialog?.querySelector('[data-invitation-details-close]');
        busy=true;button.disabled=true;button.setAttribute('aria-busy','true');button.textContent='Отзываем…';
        if(close)close.disabled=true;
        error.hidden=true;
        let revoked=false;
        try{
            const payload=new FormData(form);payload.set('decision','revoke');
            const response=await fetch(form.action,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'},body:payload});
            const data=await response.json().catch(()=>({}));
            if(!response.ok||data.status!=='revoked')throw Error(Object.values(data.errors||{}).flat()[0]||data.message||'Не удалось отозвать приглашение.');
            revoked=true;
            doc.dispatchEvent(new CustomEvent('mskba:invitation-revoked'));
            detail.replaceWith(await detailFragment(detail.dataset.detailUrl));
        }catch(reason){
            if(revoked){
                button.remove();
                const status=detail.querySelector('.account-contracts-workspace__status');
                if(status)status.textContent='Отозвано';
                const retry=doc.createElement('button');retry.type='button';retry.className='button secondary';retry.textContent='Обновить';
                retry.addEventListener('click',async()=>{try{detail.replaceWith(await detailFragment(detail.dataset.detailUrl));}catch(e){error.textContent=e.message;}});
                form.append(retry);
                error.textContent='Приглашение отозвано. Не удалось обновить детали.';
            }else error.textContent=reason.message;
            error.hidden=false;
        }finally{
            busy=false;button.disabled=false;button.removeAttribute('aria-busy');button.textContent='Отозвать';if(close)close.disabled=false;
        }
    });
}
function init(){
    document.querySelectorAll('[data-invitation-composer-tabs]').forEach(initInvitationComposer);
    initInvitationDetails();
}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});else init();
