// Save only completed attempts; keep normal frame transport independent.
export function applyShotProgress(skills,attempts){
    const values={...skills};
    for(const {kind,cap,made} of attempts){
        const old=Math.round((values[kind]??5)*1000);
        const delta=made?Math.round(100*950/cap):-Math.round(10*cap/950);
        values[kind]=Math.max(0,Math.min(10000,old+delta))/1000;
    }
    return values;
}
export function createShotProgress(courtId,initial,onSkills,onStatus){
    let confirmed={...initial};
    const publish=()=>onSkills(applyShotProgress(confirmed,pending));
    let pending=[],sending=false,timer=null,retry=0,disposed=false;
    const schedule=delay=>{if(timer!==null)return;timer=setTimeout(()=>{timer=null;flush();},delay);};
    async function flush(){
        if(sending||!pending.length)return;
        sending=true;
        const batch=pending.slice(0,20);
        try{
            const response=await fetch('/court-games/'+courtId+'/shots',{
                method:'POST',credentials:'same-origin',keepalive:true,
                headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content||''},
                body:JSON.stringify({attempts:batch})
            });
            if(!response.ok){
                if(response.status===429||response.status>=500)throw new Error('retry');
                pending.splice(0,batch.length);retry=0;publish();onStatus('Не удалось сохранить результат броска');return;
            }
            const data=await response.json();pending.splice(0,batch.length);
            retry=0;confirmed=data.skills;publish();onStatus(pending.length?'Сохраняем результат…':'');
        }catch{
            retry++;onStatus('Результаты ожидают сохранения');
        }finally{
            sending=false;
            if(pending.length&&(!disposed||retry===0))schedule(retry?Math.min(15000,1000*2**Math.min(retry,4)):250);
        }
    }
    const flushOnExit=()=>{if(timer!==null)clearTimeout(timer);timer=null;flush();};
    window.addEventListener('pagehide',flushOnExit);
    return {
        record(attempt){
            if(disposed)return;
            pending.push({...attempt,id:crypto.randomUUID()});publish();
            onStatus('Сохраняем результат…');schedule(250);
        },
        dispose(){disposed=true;window.removeEventListener('pagehide',flushOnExit);flushOnExit();}
    };
}
