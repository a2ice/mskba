export function pickGuide(actors) {
    const bots = actors.filter(p => p.visible && !p.seated);
    return bots.find(p => p.statistician)
        ?? bots.find(p => !p.locked && !p.carrying && (p.idle || p.warming || p.resting))
        ?? bots[0] ?? null;
}

export function presentation(ms) {
    const seconds = Math.ceil(Math.max(0,ms)/1000);
    return {
        label:Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0'),
        red:ms < 30000, large:ms <= 15000,
    };
}

// Keep only the route traversed in this tab, never an arbitrary redirect URL.
export function routeAfter(path, from, to) {
    const previous = path.lastIndexOf(from);
    const trail = previous < 0 ? [from] : path.slice(0,previous+1);
    const back = trail.indexOf(to);
    return back < 0 ? [...trail,to] : trail.slice(0,back+1);
}

export function mountGuest(root, visit, scene) {
    const timer = document.createElement('output');
    timer.className='court-points';
    timer.setAttribute('role','timer');
    timer.setAttribute('aria-label','Осталось времени в зале');
    timer.style.cssText='left:50%;transform:translateX(-165%);pointer-events:none;font-variant-numeric:tabular-nums';
    timer.hidden=true;timer.style.display='none';
    (root.querySelector('.court-points')?.parentNode ?? root).append(timer);
    let retryAt=0, state, start, interval, mode='free', dialog, last, pending=false;
    const remaining = () => Math.max(0,state.ms-(state.paused ? 0 : performance.now()-start));
    function stop() {
        clearInterval(interval);
        interval=null;
        retryAt=0;
        dialog?.remove();
        dialog=null;
        state=null;
        last=null;
        pending=false;
        timer.hidden=true;timer.style.display='none';
        mode='free';
        scene.guest?.reset();
    }
    function offer() {
        mode='offer';
        root.querySelector('.court-menu-toggle[aria-expanded="true"]')?.click();
        const guide=scene.guest?.freeze();
        const title=guide?.name || 'Тренер';
        const prefix=['Тут такое дело... ','Мне жаль, но ','К сожалению, '][Math.floor(Math.random()*3)];
        dialog=document.createElement('dialog');
        dialog.className='app-court-live';
        dialog.style.cssText='position:absolute;z-index:20;pointer-events:auto;inset:auto 0 12%;width:min(92%,30rem);padding:1rem;border-radius:1rem';
        const heading=document.createElement('strong');
        heading.textContent=title+(guide?.statistician?' (статист)':'')+':';
        const message=document.createElement('p');
        message.textContent=prefix+'время нахождения в зале вышло, но ты можешь продолжить, если войдешь на портал!';
        const actions=document.createElement('div');
        actions.className='app-court-live-actions';
        const login=document.createElement('button');
        login.type='button';
        login.className='app-court-live-button';
        login.textContent='Войти на портал';
        login.dataset.authTrigger='';
        login.dataset.authRedirect=location.pathname+location.search+'#game';
        login.addEventListener('click',e=>{
            const auth=new CustomEvent('court:auth',{cancelable:true,detail:{
                success:()=>visit.action('sync'),
            }});
            if(!root.dispatchEvent(auth)){e.preventDefault();e.stopPropagation();}
        });
        const decline=document.createElement('button');
        decline.type='button';
        decline.className=login.className;
        decline.textContent='Как-нибудь в следующий раз!';
        decline.onclick=()=>{
            mode='leaving';
            actions.remove();
            message.textContent='Тогда ждем тебя снова где-то через полчасика, скажем в '+state.returnAt+', ок?';
            scene.guest.leave();
        };
        actions.append(login,decline);
        dialog.append(heading,message,actions);
        root.append(dialog);
        dialog.show();
    }
    function tick() {
        if (!state || mode==='offer' || mode==='leaving') return;
        const ms=remaining(), ui=presentation(ms);
        const key=ui.label+ui.red+ui.large;
        if (key!==last) {
            timer.textContent=ui.label;
            timer.style.color=ui.red?'#ff5252':'';
            timer.style.fontSize=ui.large?'1.5rem':'1rem';
            last=key;
        }
        if (state.paused || !ui.large) {
            if (mode==='chase') scene.guest.reset();
            mode='free';
            return;
        }
        if (!state.ms) {
            if (mode==='free' && scene.guest.transit()) {
                mode='leaving';
                return;
            }
            offer();
            return;
        }
        if (mode==='free') {
            mode='chase';
            scene.guest.chase();
        }
        if (!pending && performance.now()>=retryAt && (!ms || scene.guest.caught())) {
            pending=true;
            visit.action(ms?'caught':'sync').catch(()=>{
                retryAt=performance.now()+3000;
            }).finally(()=>{pending=false;});
        }
    }
    root.addEventListener('court:state',({detail})=>{
        if (!detail.guest) { stop(); return; }
        state=detail;
        start=performance.now();
        timer.hidden=false;timer.style.display='';
        interval??=setInterval(tick,150);
        tick();
    });
    root.addEventListener('court:near',e=>{
        if (state && !state.bonus && remaining()>0 && remaining()<30000 && e.detail.eventId)
            visit.action('near',e.detail.eventId);
    });
    root.addEventListener('court:exit',stop);
    return stop;
}

export function courtRoute(root, id, storage=sessionStorage) {
    const key='mskba:guest-path';
    let saved;
    try { saved=JSON.parse(storage.getItem(key)); } catch {}
    const linked=saved?.path?.at(-1)===id && Date.now()-saved.at<60000;
    const path=linked?saved.path:[id];
    let returning=linked && saved.returning;
    try { storage.removeItem(key); } catch {}
    function cross(target, backwards=false){
        if(!Number.isSafeInteger(target) || target<=0 || target===id)return;
        try {
            storage.setItem(key,JSON.stringify({path:routeAfter(path,id,target),at:Date.now(),returning:backwards}));
        } catch {}
    }
    root.addEventListener('court:transit', e=>{e.detail.skip=!!returning;});
    root.addEventListener('court:state', e=>{
        if(e.detail.ms>0 || !e.detail.guest)returning=false;
    });
    root.addEventListener('court:exit', e=>{
        if(e.detail.via==='court')cross(Number(e.detail.to),!!e.detail.returning);
    });
    root.addEventListener('court:destination', e=>{
        const target=path.at(-2);
        if(!target)return;
        const door={id:target,point:null,go:null};
        root.dispatchEvent(new CustomEvent('court:resolve-door',{detail:door}));
        if(!door.point || typeof door.go!=='function')return;
        e.detail.point=door.point;
        e.detail.exit=async()=>{
            const detail={via:'court',to:target,returning:true};
            root.dispatchEvent(new CustomEvent('court:exit',{detail}));
            await detail.done;
            door.go();
        };
    });
    return {linked};
}
