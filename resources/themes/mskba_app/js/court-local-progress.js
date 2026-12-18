import {applyShotProgress} from './court-game-shot-progress.js';
const prefix=userId=>'mskba:court-local-shot:v1:'+String(userId)+':';
function deviceStorage(){try{return globalThis.localStorage??null;}catch{return null;}}
export function localAttempts(userId,storage=deviceStorage()){
    const entries=[];
    if(!storage||!userId)return entries;
    try{
        for(let i=0;i<storage.length;i++){
            const key=storage.key(i);if(!key?.startsWith(prefix(userId)))continue;
            try{
                const entry=JSON.parse(storage.getItem(key));
                if(entry?.attempt?.id&&key===prefix(userId)+entry.attempt.id&&Number.isInteger(entry.courtId)&&entry.courtId>0&&Number.isFinite(entry.at))entries.push({key,...entry});
            }catch{}
        }
    }catch{}
    return entries.sort((a,b)=>a.at-b.at||a.key.localeCompare(b.key));
}
export function createLocalShotProgress(courtId,userId,initial,onSkills,onStatus,storage=deviceStorage()){
    let disposed=false;
    const entries=localAttempts(userId,storage);
    const publish=()=>onSkills(applyShotProgress(initial,entries.map(e=>e.attempt)));
    return {
        initialize(){publish();if(entries.length)onStatus('Прогресс сохранён на устройстве до синхронизации.');},
        record(attempt){
            if(disposed)return;
            const id=globalThis.crypto.randomUUID(),key=prefix(userId)+id;
            const entry={courtId:Number(courtId),at:Date.now(),attempt:{...attempt,kind:attempt.kind==='freeThrow'?'mid':attempt.kind,id}};
            entries.push({key,...entry});publish();
            try{
                if(!storage)throw new Error('Storage unavailable');
                storage.setItem(key,JSON.stringify(entry));
                onStatus('Прогресс сохранён на устройстве.');
            }catch{onStatus('Хранилище недоступно: прогресс только в текущей игре.');}
        },
        dispose(){disposed=true;}
    };
}
// This is invoked only by the ordinary venue page, never the isolated game entry.
// Each attempt has the same UUID as the server idempotency key.
export async function syncLocalShotProgress(userId,{storage=deviceStorage(),send=globalThis.fetch,csrf=''}={}){
    if(!storage||!userId||typeof send!=='function')return 0;
    const pending=localAttempts(userId,storage);
    let count=0;
    while(pending.length){
        // Maintain chronological order across courts (skill clamping is order-sensitive).
        const courtId=pending[0].courtId,batch=[];
        while(pending.length&&batch.length<20&&pending[0].courtId===courtId)batch.push(pending.shift());
        try{
            const response=await send('/court-games/'+courtId+'/shots',{method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf},body:JSON.stringify({attempts:batch.map(e=>e.attempt)})});
            if(!response.ok)break;
            const data=await response.json();if(!data?.skills)break;
            for(const e of batch)storage.removeItem(e.key);
            count+=batch.length;
        }catch{break;}
    }
    return count;
}
export async function syncReturnedCourtProgress(){
    const userId=document.querySelector('[data-app-header][data-notification-user-id]')?.dataset.notificationUserId;
    if(!userId||document.querySelector('[data-court-3d-page]'))return 0;
    const csrf=document.querySelector('meta[name=csrf-token]')?.content||'';
    const run=()=>syncLocalShotProgress(userId,{csrf});
    try{
        if(globalThis.navigator?.locks)return await navigator.locks.request('mskba:local-court-progress:'+userId,run);
        return await run();
    }catch{return 0;}
}
