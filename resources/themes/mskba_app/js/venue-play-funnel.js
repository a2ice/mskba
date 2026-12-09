// Page and venue-popup adapters: navigation, auth, and host-specific counters only.
import {mountEventDiscussion,bindBackdropDismiss} from '../../../js/event-social-wall.js';
import {stageContextualAction} from './contextual-action.js';
import {resolveEventPane,consumeEventPreviewIntent} from './schedule-studio/event-context.js';

const deleteDialog=document.querySelector('[data-venue-play-delete-dialog]');
const login=()=>{
    window.dispatchEvent(new CustomEvent('mskba:auth:open',{detail:{mode:'login',stayOnPage:true}}));
    const legacy=document.querySelector('[data-venue-booking-auth], [data-modal-target="auth-entry-classic"]');
    if(legacy&&!document.querySelector('[data-app-auth-root]'))legacy.click();
};
const toast=(message,failed=false,dialog=null)=>window.dispatchEvent(new CustomEvent('mskba:action-toast',{detail:{message,failed,...(dialog?{dialog}:{})}}));

for(const page of document.querySelectorAll('[data-venue-play-page]')){
    if(!deleteDialog)continue;
    const legacy=page.hasAttribute('data-event-discussion-legacy');
    const native=page.hasAttribute('data-event-native-discussion');
    const readonly=page.hasAttribute('data-event-report-readonly');
    const host=native||readonly?page.closest('[data-native-event-page]'):null;
    const cta=host?.querySelector('[data-event-participate]');
    const resumeKey='mskba:event-rsvp:'+location.pathname;
    const syncCTA=()=>{if(cta)cta.textContent=['confirmed','tentative'].includes(page.dataset.eventStatus)?'Не участвовать':'Участвовать';};
    const paintAudience=roster=>{
        const avatars=host?.querySelector('[data-event-audience-avatars]'),count=host?.querySelector('[data-event-audience-count]');
        if(!avatars||!count)return;
        avatars.replaceChildren();
        const members=roster.members.filter(m=>m.status!=='left'||m.organizer);
        for(const m of members.slice(0,7)){
            const avatar=document.createElement('span');avatar.className='app-venue-interest-summary__avatar';avatar.dataset.status=m.status;avatar.title=m.name;
            if(m.avatar_url){const img=document.createElement('img');img.src=m.avatar_url;img.alt='';avatar.append(img);}
            else avatar.innerHTML='<svg aria-hidden="true" viewBox="0 0 24 24"><use href="#user"/></svg>';
            avatars.append(avatar);
        }
        const n=members.length,ones=n%10,mod=n%100;
        count.textContent=n+' '+(mod>=11&&mod<=14?'участников':ones===1?'участник':ones>=2&&ones<=4?'участника':'участников');
    };
    let pendingGuestResponse=null;
    const guestNative=status=>{
        if(!status){login();return;}
        pendingGuestResponse=status;
        document.getElementById('event-auth-required')?.showModal();
    };
    const controller=mountEventDiscussion(page,{
        deleteDialog,
        authenticated:page.dataset.authenticated==='1',
        guestResponse:native?guestNative:login,
        contextualAction:native?stageContextualAction:null,
        toast,
        onRosterUpdate:(_pane,roster,counts)=>{
            if(native||readonly){paintAudience(roster);syncCTA();}
            if(!legacy||!counts)return;
            const count=document.querySelector('[data-event-confirmed-count]');
            if(count)count.textContent=String(counts.confirmed??0)+(roster.max_participants>0?'/'+roster.max_participants:'');
        },
        onParticipationSaved:(_pane,result)=>{
            if(native){page.dataset.eventStatus=result.status;syncCTA();try{sessionStorage.removeItem(resumeKey);}catch{}}
            if(!legacy)return;
            document.querySelectorAll('.event-response__button').forEach(button=>
                button.classList.toggle('is-active',button.closest('form')?.querySelector('[name="status"]')?.value===result.status));
        },
    });
    controller.paintButtons(page);
    void controller.refreshRoster(page);
    if(native){
        syncCTA();
        cta?.addEventListener('click',()=>document.getElementById(['confirmed','tentative'].includes(page.dataset.eventStatus)?'event-leave':'event-participate')?.showModal());
        host?.querySelector('#event-discussion')?.addEventListener('click',e=>{
            if(!e.target.closest('.venue-play-dialog__participation-link')||!cta)return;
            e.preventDefault();cta.click();
        });
        document.querySelectorAll('[data-event-response-choice]').forEach(b=>b.addEventListener('click',()=>{b.closest('dialog')?.close();void controller.respond(page,b.dataset.eventResponseChoice);}));
        const authNotice=document.getElementById('event-auth-required');
        authNotice?.addEventListener('close',()=>{pendingGuestResponse=null;});
        document.querySelector('[data-event-auth-login]')?.addEventListener('click',()=>{
            const status=pendingGuestResponse;pendingGuestResponse=null;
            if(!status)return;
            try{sessionStorage.setItem(resumeKey,JSON.stringify({status,at:Date.now()}));}catch{}
            authNotice?.close();login();
        });
        const resume=()=>{
            let saved;try{saved=JSON.parse(sessionStorage.getItem(resumeKey)||'null');sessionStorage.removeItem(resumeKey);}catch{}
            if(saved&&Date.now()-saved.at<20*60*1000&&['confirmed','tentative','left'].includes(saved.status))void controller.respond(page,saved.status);
        };
        window.addEventListener('mskba:auth:success',()=>{controller.setAuthenticated(true);resume();});
        window.addEventListener('mskba:auth:cancel',()=>{try{sessionStorage.removeItem(resumeKey);}catch{}});
        if(controller.authenticated)queueMicrotask(resume);
        let previewIntent=null;
        try{previewIntent=consumeEventPreviewIntent(sessionStorage,location.pathname);}catch{}
        if(previewIntent)queueMicrotask(()=>{
            if(previewIntent==='discussion')controller.jumpToMessages(page);
            else void controller.respond(page,previewIntent);
        });
    }else if(page.hasAttribute('data-event-report-wall')){
        window.addEventListener('mskba:auth:success',()=>{controller.setAuthenticated(true);void controller.refreshRoster(page);});
    }else window.addEventListener('mskba:auth:success',()=>window.location.reload());
    if(native || page.hasAttribute('data-event-report-wall')){
        window.setInterval(()=>{if(document.visibilityState!=='hidden'&&!controller.savingPane)void controller.refreshWall(page,null,false,false);},15000);
    }
    if(legacy){
        // Keep legacy sport/registration-specific actions in their existing host.
        document.querySelectorAll('form[action*="/participants/me"]').forEach(form=>{
            if(form.action!==new URL(page.dataset.eventParticipationUrl,location.href).href||!form.querySelector('[name="status"]'))return;
            form.addEventListener('submit',async event=>{
                event.preventDefault();
                const button=form.querySelector('[type="submit"]');
                if(button?.disabled)return;
                if(button)button.disabled=true;
                try{await controller.respond(page,form.querySelector('[name="status"]').value);}
                finally{if(button)button.disabled=false;}
            });
        });
        // Preserve the old page's passive polling without jumping away from history.
        window.setInterval(()=>{
            if(document.visibilityState!=='hidden'&&!controller.savingPane)void controller.refreshWall(page,null,false,false);
        },15000);
    }
}

function mountVenuePopup(dialog,authNotice){
    if(!dialog||!authNotice||!deleteDialog||typeof dialog.showModal!=='function')return;
    const choice=dialog.querySelector('[data-venue-play-step="choice"]');
    const list=dialog.querySelector('[data-venue-play-step="list"]');
    const detail=dialog.querySelector('[data-venue-play-step="detail"]');
    const listFooter=dialog.querySelector('[data-venue-play-list-footer]');
    const detailFooter=dialog.querySelector('[data-venue-play-detail-footer]');
    const title=dialog.querySelector('[data-venue-play-title]');
    const messagesJump=dialog.querySelector('[data-venue-play-messages-jump]');
    const resumeKey='mskba:venue-play-resume:'+location.pathname;
    let selectedId=null,pendingResponse=null;
    const getPane=id=>dialog.querySelector('[data-venue-play-pane="'+Number(id)+'"]');
    const saveResume=()=>{try{sessionStorage.setItem(resumeKey,JSON.stringify({id:selectedId,status:pendingResponse,at:Date.now()}));}catch{}};
    const clearResume=()=>{try{sessionStorage.removeItem(resumeKey);}catch{}};
    const guestResponse=status=>{pendingResponse=status;dialog.close();authNotice.showModal();};
    const controller=mountEventDiscussion(dialog,{
        deleteDialog,
        authenticated:dialog.dataset.authenticated==='1',
        guestResponse,
        contextualAction:stageContextualAction,
        toast:(message,failed)=>toast(message,failed,dialog),
        onRosterUpdate:(pane,_roster,counts)=>{
            const card=dialog.querySelector('[data-venue-play-preview="'+Number(pane.dataset.venuePlayPane)+'"] [data-venue-play-card-count]');
            if(card&&counts&&Number.isInteger(counts.confirmed))card.textContent=counts.confirmed+' пойдут · Подробнее';
        },
        onParticipationSaved:()=>{pendingResponse=null;clearResume();},
    });
    function showChoice(){
        if(!choice){showList();return;}
        selectedId=null;choice.hidden=false;list.hidden=true;detail.hidden=true;listFooter.hidden=true;detailFooter.hidden=true;
        title.textContent='Хочу здесь играть';messagesJump.hidden=true;
        choice.querySelector('button:not(:disabled)')?.focus({preventScroll:true});
    }
    function showList(){
        if(choice)choice.hidden=true;
        selectedId=null;list.hidden=false;detail.hidden=true;listFooter.hidden=false;detailFooter.hidden=true;
        title.textContent=choice?'Мероприятия на площадке':'Хочу здесь играть';
        messagesJump.hidden=true;
        if(choice)(list.querySelector('[data-venue-play-preview]')||listFooter.querySelector('[data-venue-play-create]'))?.focus({preventScroll:true});
    }
    function showEvent(id){
        const pane=getPane(id);if(!pane)return;
        if(choice)choice.hidden=true;
        selectedId=Number(id);list.hidden=true;detail.hidden=false;listFooter.hidden=true;detailFooter.hidden=false;
        detailFooter.querySelectorAll('[data-venue-play-event-link]').forEach(el=>{el.hidden=Number(el.dataset.venuePlayEventLink)!==selectedId;});
        // Different event cards must open at the start of their own detail view.
        detail.scrollTop=0;
        detail.querySelectorAll('[data-venue-play-pane]').forEach(el=>{el.hidden=el!==pane;});
        title.textContent='Мероприятие';
        messagesJump.hidden=false;
        controller.paintButtons(pane);
        if(controller.savingPane!==pane)void controller.refreshRoster(pane);
    }
    function open(){
        if(!dialog.open)dialog.showModal();
        if(selectedId)showEvent(selectedId);else showChoice();
    }
    document.addEventListener('click',event=>{
        const direct=event.target.closest?.('[data-venue-play-open-event]');
        if(direct){
            if(event.button!==0||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
            const id=Number(direct.dataset.venuePlayOpenEvent);
            // Keep a real link fallback if the event is no longer available.
            if(!getPane(id))return;
            event.preventDefault();
            if(!dialog.open)dialog.showModal();
            showEvent(id);
            return;
        }
        const opener=event.target.closest?.('[data-venue-play-open]');
        if(!opener||opener.disabled)return;
        event.preventDefault();selectedId=null;open();
    });
    // Calendar entrypoints reuse this already-authorized public event pane.
    // URL matching is exact; unknown events keep their normal page fallback.
    dialog.addEventListener('mskba:venue-play-context',event=>{
        const {eventUrl,intent}=event.detail||{};
        if(controller.savingPane)return;
        const pane=resolveEventPane(detail.querySelectorAll('[data-venue-play-pane]'),eventUrl,intent,location.href);
        if(!pane)return;
        const id=Number(pane.dataset.venuePlayPane);
        if(getPane(id)!==pane)return;
        if(!dialog.open)dialog.showModal();
        showEvent(id);
        event.preventDefault();
        if(intent==='discussion')controller.jumpToMessages(pane);
        else void controller.respond(pane,intent);
    });
    choice?.querySelector('[data-venue-play-action="events"]')?.addEventListener('click',showList);
    dialog.querySelector('[data-venue-play-list-back]')?.addEventListener('click',showChoice);
    dialog.addEventListener('mskba:venue-play-return',event=>{
        if(!choice)return;
        if(!dialog.open)dialog.showModal();
        if(event.detail?.step==='list')showList();else showChoice();
    });
    dialog.querySelectorAll('[data-venue-play-preview]').forEach(button=>
        button.addEventListener('click',()=>showEvent(button.dataset.venuePlayPreview)));
    messagesJump.addEventListener('click',()=>{const pane=getPane(selectedId);if(pane)controller.jumpToMessages(pane);});
    dialog.querySelector('[data-venue-play-back]')?.addEventListener('click',showList);
    dialog.querySelectorAll('[data-venue-play-close]').forEach(button=>
        button.addEventListener('click',()=>dialog.close()));
    authNotice.querySelectorAll('[data-venue-play-auth-close]').forEach(button=>
        button.addEventListener('click',()=>authNotice.close()));
    authNotice.querySelector('[data-venue-play-auth-login]')?.addEventListener('click',()=>{
        saveResume();authNotice.close();
        window.dispatchEvent(new CustomEvent('mskba:auth:open',{detail:{mode:'login',stayOnPage:true}}));
        const legacy=document.querySelector('[data-venue-booking-auth], [data-modal-target="auth-entry-classic"]');
        if(legacy&&!document.querySelector('[data-app-auth-root]'))legacy.click();
    });
    const resume=()=>{
        try{if(sessionStorage.getItem('mskba:auth:pending-flow')==='quick-event')return;}catch{}
        let saved=null;try{saved=JSON.parse(sessionStorage.getItem(resumeKey)||'null');}catch{}
        if(!saved || Date.now()-saved.at>20*60*1000){clearResume();return;}
        clearResume();
        if(!getPane(saved.id))return;
        selectedId=Number(saved.id);pendingResponse=saved.status||null;
        open();
        if(pendingResponse){const status=pendingResponse;pendingResponse=null;void controller.respond(getPane(selectedId),status);}
        else clearResume();
    };
    window.addEventListener('mskba:auth:success',()=>{controller.setAuthenticated(true);dialog.dataset.authenticated='1';resume();});
    window.addEventListener('mskba:auth:cancel',()=>{pendingResponse=null;clearResume();});
    if(controller.authenticated)queueMicrotask(resume);

    bindBackdropDismiss(dialog);
    bindBackdropDismiss(authNotice);
}
mountVenuePopup(document.querySelector('[data-venue-play-dialog]'),document.querySelector('[data-venue-play-auth-notice]'));
