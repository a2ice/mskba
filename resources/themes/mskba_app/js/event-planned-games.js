import {mountEventGameEditor} from '../../../js/event-game-editor.js';
import {createPlannedGamesSync} from '../../../js/event-planned-games-sync.js';

const root=document.querySelector('[data-event-planned-games]');
const editorDialog=document.getElementById('event-page-game-editor');
const deleteDialog=document.getElementById('event-page-game-plan-delete');
if(root){
    const csrf=()=>document.querySelector('meta[name="csrf-token"]')?.content||'';
    const read=async(response)=>{
        const data=await response.json().catch(()=>null);
        if(!response.ok||response.redirected||!data){
            const errors=response.status===422?data?.errors||{}:{};
            const error=Error(Object.values(errors).flat()[0]|| (response.status===419?'Сессия истекла. Обновите страницу.':'Не удалось выполнить действие. Повторите попытку.'));
            error.errors=errors;throw error;
        }
        return data;
    };
    const mutate=async(url,method,value)=>read(await fetch(url,{
        method,credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf(),'X-Requested-With':'XMLHttpRequest'},
        ...(value?{body:JSON.stringify(value)}:{}),
    }));
    const list=root.querySelector('[data-planned-games-list]');
    const status=root.querySelector('[data-planned-games-status]');
    const retry=root.querySelector('[data-planned-games-refresh]');
    const sync=createPlannedGamesSync({
        mutate,
        async load(){
            const response=await fetch(root.dataset.refreshUrl,{credentials:'same-origin',cache:'no-store',headers:{Accept:'text/html'}});
            if(!response.ok||response.redirected)throw Error('Не удалось обновить список.');
            const page=new DOMParser().parseFromString(await response.text(),'text/html');
            const fresh=page.querySelector('[data-planned-games-list]');
            if(!fresh)throw Error('Не удалось обновить список.');
            return fresh;
        },
        replace(fresh){list.replaceChildren(...Array.from(fresh.childNodes));},
        state({busy,stale,message}){
            list.setAttribute('aria-busy',String(busy));
            list.querySelectorAll('button').forEach(button=>button.disabled=busy||stale);
            status.textContent=message;status.hidden=!message;
            retry.hidden=!stale;retry.disabled=busy;
        },
    });
    const restoreFocus=(id,action='[data-planned-game-edit]')=>{
        const row=id?document.getElementById('planned-game-'+id):null;
        const target=[row?.querySelector(action),root.querySelector('[data-planned-game-add]'),!retry.hidden?retry:null].find(button=>button&&!button.disabled);
        target?.focus({preventScroll:true});
    };
    retry.addEventListener('click',()=>sync.refresh());
    root.addEventListener('click',async event=>{
        const trigger=event.target.closest('[data-planned-invite-action]');
        if(!trigger||!root.contains(trigger)||trigger.disabled||sync.blocked())return;
        const row=trigger.closest('[data-planned-game-row]');
        const error=row?.querySelector('[data-planned-invite-error]');
        if(error)error.hidden=true;
        try{
            await sync.perform(trigger.dataset.url,trigger.dataset.method,trigger.dataset.payload?JSON.parse(trigger.dataset.payload):undefined,'Приглашение обновлено.');
            restoreFocus(row.id.replace('planned-game-',''),'[data-planned-invite-action]');
        }catch(e){if(error){error.textContent=e.message;error.hidden=false;}}
    });
    if(editorDialog&&deleteDialog){
        let focusAfterClose=null;
        const editor=mountEventGameEditor(editorDialog,{
            async searchTeams(query,exclude){
                const url=new URL(root.dataset.searchUrl,location.origin);
                url.searchParams.set('q',query);if(exclude!==null)url.searchParams.set('exclude_id',String(exclude));
                const data=await read(await fetch(url,{headers:{Accept:'application/json'},credentials:'same-origin'}));
                return Array.isArray(data.teams)?data.teams:[];
            },
            async onSave(value,teams,row){
                const data=await sync.perform(row?row.dataset.updateUrl:root.dataset.createUrl,row?'PUT':'POST',value,row?'Игра сохранена.':'Игра добавлена.');
                focusAfterClose=data.game_id;
            },
        });
        editorDialog.addEventListener('close',()=>{if(focusAfterClose!==null){restoreFocus(focusAfterClose);focusAfterClose=null;}});
        let selected=null,deleting=false,deleted=false;
        const confirm=deleteDialog.querySelector('[data-game-plan-delete-confirm]');
        const error=deleteDialog.querySelector('[data-game-plan-delete-error]');
        const options=deleteDialog.querySelector('[data-game-cancel-options]');
        const notify=deleteDialog.querySelector('[data-game-cancel-notify]');
        const reason=deleteDialog.querySelector('[data-game-cancel-reason]');
        root.addEventListener('click',event=>{
            const trigger=event.target.closest('button');
            if(!trigger||!root.contains(trigger)||trigger.disabled||sync.blocked())return;
            if(trigger.matches('[data-planned-game-add]')){editor.open();return;}
            const row=trigger.closest('[data-planned-game-row]');
            if(!row)return;
            const config=JSON.parse(row.dataset.gameConfig),teams=JSON.parse(row.dataset.gameTeams);
            if(trigger.matches('[data-planned-game-edit]'))editor.open(config,teams,row);
            if(trigger.matches('[data-planned-game-delete]')){
                selected=row;error.hidden=true;deleted=false;
                options.hidden=row.dataset.gameHasHistory!=='1';notify.checked=true;reason.value='';
                deleteDialog.showModal();
            }
        });
        deleteDialog.querySelectorAll('[data-game-plan-delete-cancel]').forEach(button=>button.addEventListener('click',()=>{if(!deleting)deleteDialog.close();}));
        deleteDialog.addEventListener('cancel',e=>{if(deleting)e.preventDefault();});
        deleteDialog.addEventListener('close',()=>{if(deleted)restoreFocus(null);selected=null;deleted=false;});
        confirm.addEventListener('click',async()=>{
            if(deleting||!selected||sync.blocked())return;
            deleting=true;confirm.disabled=true;error.hidden=true;
            const label=confirm.textContent;confirm.textContent='Удаляем…';
            try{
                await sync.perform(selected.dataset.deleteUrl,'DELETE',options.hidden?undefined:{notify:notify.checked,reason:reason.value.trim()||null},options.hidden?'Игра удалена.':'Игра отменена.');
                deleted=true;deleteDialog.close();
            }catch(e){error.textContent=e.message;error.hidden=false;}
            finally{deleting=false;confirm.disabled=false;confirm.textContent=label;}
        });
    }
}
