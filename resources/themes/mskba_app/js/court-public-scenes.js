import {mountGuest,courtRoute} from './court-guest.js';
import {isCourtGameHash,isCourtGameActive,courtGameHash,normalizeCourtGameUrl,exitDedicatedCourt} from './court-game-url.js';
import {createCourtVisit} from './court-visit.js';
// Public read-only models: load Three.js only near the visible scene.
const publicCourtScenes=new Map();
const dedicatedCourt=document.querySelector('[data-court-3d-page]');
if(dedicatedCourt)normalizeCourtGameUrl();
function redirectLegacyCourt(){
    const link=document.querySelector('[data-court-3d-legacy]');
    if(!dedicatedCourt&&link&&isCourtGameHash()){
        const next=new URL(link.href,location.href);
        next.search=location.search;next.hash=location.hash;location.replace(next.href);return true;
    }
    return false;
}
redirectLegacyCourt();

function gameSceneRoot(){
    for(const [root,state] of publicCourtScenes)if(state.dialog?.open&&state.hashManaged)return root;
    return document.querySelector('[data-public-court-scene]:not([data-public-scene-static])')
        || null;
}
function setGameHash(open){
    if(dedicatedCourt)return;
    if(open && !isCourtGameHash())history.replaceState(history.state,'',location.pathname+location.search+courtGameHash());
    else if(!open && isCourtGameHash())history.replaceState(history.state,'',location.pathname+location.search);
}
function syncGameHash(){
    if(redirectLegacyCourt())return;
    if(dedicatedCourt)normalizeCourtGameUrl();
    if(isCourtGameActive()){
        const root=gameSceneRoot();
        if(root){const state=publicCourtScenes.get(root);state?.load();state?.scene?.syncGameView();}
    }else{
        for(const state of publicCourtScenes.values())if(state.dialog?.open && state.hashManaged)state.dialog.close();
    }
}
function initPublicCourtScenes(){
 for(const [root,state] of publicCourtScenes){
    if(!root.isConnected || (state.scope && !state.scope.isConnected)){
        state.observer.disconnect();
        state.stopGuest?.();
        if(state.dialog?.open){state.removing=true;state.dialog.close();}
        state.scene?.dispose();
        publicCourtScenes.delete(root);
    }
 }
 document.querySelectorAll('[data-public-court-scene]').forEach(root=>{
    if(publicCourtScenes.has(root))return;
    const state={scope:root.closest('[data-venue-schedule-court]')};
    const visit=dedicatedCourt&&root.dataset.courtGameId?createCourtVisit(root,root.dataset.courtGameId):null;
    if(visit){
        root.courtVisit=visit;
        courtRoute(root,Number(root.dataset.courtGameId));
        root.addEventListener('court:action',e=>visit.action(e.detail.op,e.detail.eventId));
        root.addEventListener('court:exit',e=>{e.detail.done=visit.exit(e.detail.via);});
    }
    const loader=dedicatedCourt?.querySelector('[data-court-3d-loading]');
    if(dedicatedCourt){
        state.exit=(via=null)=>{
            if(state.leaving)return;state.leaving=true;state.observer?.disconnect();
            if(via)visit?.exit(via);state.stopGuest?.();
            const navigate=url=>{
                if(!visit){location.replace(url);return;}
                Promise.race([visit.flush(),new Promise(resolve=>setTimeout(resolve,1500))]).then(()=>location.replace(url));
            };
            if(loader&&!state.dialog?.open)dedicatedCourt.append(loader);
            try{exitDedicatedCourt({scene:state.scene,root,loader,returnUrl:dedicatedCourt.dataset.returnUrl,navigate,leaveNative:()=>state.endImmersion?.()});}
            catch{navigate(dedicatedCourt.dataset.returnUrl);}
        };
        loader?.querySelector('a')?.addEventListener('click',e=>{e.preventDefault();state.exit();});
        window.addEventListener('pageshow',e=>{if(e.persisted&&state.leaving)location.reload();});
    }
    const load=()=>{
        if(state.leaving)return;
        if(state.open){if(isCourtGameActive() && root===gameSceneRoot())state.open();return;}
        if(state.loading)return;
        state.loading=true;
        observer.disconnect();
        const config=JSON.parse(root.querySelector('[data-court-scene-config]').textContent);
        import('./venue-creator-scene.js').then(({mountCourtScene})=>{
            if(!root.isConnected || !publicCourtScenes.has(root)||state.leaving)return;
            const scene=mountCourtScene(root,()=>config,()=>!root.hasAttribute('data-public-scene-static')||root.hasAttribute('data-public-scene-rotate'),{compact:true,play:root.hasAttribute('data-court-game-id'),courtId:root.dataset.courtGameId||null,networkEnabled:root.dataset.courtNetworkEnabled==='1',players:JSON.parse(root.querySelector('[data-court-game-players]')?.textContent||'[]')});
            state.scene=scene;
            if(!scene){root.hidden=true;throw new Error('WebGL недоступен');}
            scene.setView(1);
            const expand=root.querySelector('[data-public-scene-expand]');
            if(!expand)return;
            expand.hidden=false;
            const dialog=document.createElement('dialog');
            state.dialog=dialog;
            dialog.className='app-venue-court-scene-dialog';
            dialog.setAttribute('aria-label','3D-модель игровой зоны');
            const anchor=document.createComment('public court scene');
            const icon=expand.innerHTML;
            const playable=root.hasAttribute('data-court-game-id');
            let immersion=null,fullscreenPending=false;
            const fullscreenElement=()=>document.fullscreenElement||document.webkitFullscreenElement||null;
            const requestNative=root.requestFullscreen||root.webkitRequestFullscreen;
            if(visit)state.stopGuest=mountGuest(root,visit,scene);
            const exitNative=()=>document.exitFullscreen||document.webkitExitFullscreen;
            const nativeAvailable=()=>typeof requestNative==='function'&&
                (document.fullscreenEnabled??document.webkitFullscreenEnabled??true);
            const standalone=()=>window.matchMedia('(display-mode: standalone)').matches||
                window.matchMedia('(display-mode: fullscreen)').matches||navigator.standalone===true;
            const immersiveButton=document.createElement('button');
            immersiveButton.type='button';
            immersiveButton.className='app-venue-court-immersive';
            immersiveButton.hidden=true;
            const immersiveHelp=document.createElement('div');
            immersiveHelp.className='app-venue-court-immersive-help';
            immersiveHelp.hidden=true;
            immersiveHelp.setAttribute('role','status');
            immersiveHelp.textContent='Браузер не разрешает скрыть свои панели из игры. В Safari открой меню страницы и выбери «Скрыть панель инструментов». Для возврата коснись края экрана с панелью. Для игры без адресной строки можно добавить сайт на экран «Домой» с опцией «Открыть как веб-приложение».';
            if(playable)root.append(immersiveButton,immersiveHelp);
            function updateImmersion(){
                const active=fullscreenElement()===root;
                const label=active?'Вернуть панели браузера':nativeAvailable()?'Во весь экран':'Как скрыть панели браузера';
                immersiveButton.hidden=!playable||!dialog.open||(!active&&standalone());
                immersiveButton.textContent=active?'↙ '+label:'⛶ Во весь экран';
                immersiveButton.title=label;
                immersiveButton.setAttribute('aria-label',label);
                immersiveButton.setAttribute('aria-pressed',String(active));
                if(active)immersiveHelp.hidden=true;
                scene.request();
            }
            function leaveNative(){
                if(fullscreenElement()!==root)return;
                try{Promise.resolve(exitNative()?.call(document)).catch(()=>{});}catch{/* Browser already exited. */}
            }
            function enterNative(showHelp=false){
                if(!playable||!dialog.open||fullscreenPending||standalone()||fullscreenElement())return;
                if(!nativeAvailable()){
                    if(showHelp)immersiveHelp.hidden=false;
                    return;
                }
                fullscreenPending=true;
                try{
                    // Call inside the trusted click, before any asynchronous work.
                    Promise.resolve(requestNative===root.requestFullscreen?requestNative.call(root,{navigationUI:'hide'}):requestNative.call(root)).then(()=>{
                        if(!dialog.open)leaveNative();
                        else updateImmersion();
                    }).catch(()=>{if(showHelp&&dialog.open)immersiveHelp.hidden=false;})
                        .finally(()=>{fullscreenPending=false;});
                }catch{
                    fullscreenPending=false;
                    if(showHelp)immersiveHelp.hidden=false;
                }
            }
            immersiveButton.addEventListener('click',()=>{
                if(fullscreenElement()===root){leaveNative();return;}
                if(!immersiveHelp.hidden){immersiveHelp.hidden=true;return;}
                enterNative(true);
            });
            const editable=node=>(node instanceof Element?node:node?.parentElement)
                ?.closest('input:not([type=range]):not([type=checkbox]):not([type=radio]), textarea, select, [contenteditable]:not([contenteditable="false"])');
            function startImmersion(){
                if(!playable)return;
                immersion?.abort();
                immersion=new AbortController();
                const signal=immersion.signal;
                // Do not cancel touchstart/pointerdown: dragging, multitouch,
                // sliders, controls and scrolling panels must still work.
                const blockSelection=event=>{
                    if(!editable(event.target)&&event.cancelable)event.preventDefault();
                };
                for(const name of ['contextmenu','selectstart'])
                    dialog.addEventListener(name,blockSelection,{capture:true,signal});
                document.addEventListener('selectionchange',()=>{
                    if(!dialog.open||editable(document.activeElement))return;
                    const selection=window.getSelection();
                    if(selection&&!selection.isCollapsed&&selection.rangeCount&&selection.getRangeAt(0).intersectsNode(dialog)&&!editable(selection.anchorNode)&&!editable(selection.focusNode))
                        selection.removeAllRanges();
                },{signal});
                document.addEventListener('fullscreenchange',updateImmersion,{signal});
                document.addEventListener('webkitfullscreenchange',updateImmersion,{signal});
                updateImmersion();
            }
            function restore(){
                if(!anchor.parentNode)return;
                if(dedicatedCourt&&!state.removing){state.exit();return;}
                immersion?.abort();immersion=null;
                immersiveButton.hidden=immersiveHelp.hidden=true;
                leaveNative();
                anchor.replaceWith(root);
                root.classList.remove('is-expanded');
                expand.innerHTML=icon;
                expand.setAttribute('aria-label','На весь экран');
                expand.setAttribute('aria-expanded','false');
                dialog.remove();
                scene.request();
                if(state.hashManaged&&!state.removing)setGameHash(false);
                state.hashManaged=false;
                if(!state.removing)expand.focus({preventScroll:true});
            }
            state.endImmersion=()=>{immersion?.abort();immersion=null;leaveNative();};
            dialog.addEventListener('close',restore);
            function open(fromClick=false){
                if(dialog.open||state.leaving)return;
                if(!root.isConnected)return;
                if([...publicCourtScenes.values()].some(other=>other!==state&&other.dialog?.open))return;
                const managesHash=root===gameSceneRoot();
                root.before(anchor);
                document.body.append(dialog);
                dialog.append(root);
                root.classList.add('is-expanded');
                expand.textContent='×';
                expand.setAttribute('aria-label','Закрыть полноэкранный просмотр');
                expand.setAttribute('aria-expanded','true');
                try{
                    dialog.showModal();
                    if(visit){
                        const from=new URLSearchParams(location.search).get('from_court');
                        const ref=document.referrer?new URL(document.referrer):null;
                        const venue=ref?.origin===location.origin && /^\/venues\/[^/]+\/?$/.test(ref.pathname);
                        visit.enter(from&&/^\d+$/.test(from)?'court':venue?'venue_page':'court_page');
                    }
                    if(dedicatedCourt){
                        const loader=dedicatedCourt.querySelector('[data-court-3d-loading]');
                        if(loader){dialog.append(loader);scene.ready.then(()=>{if(!state.leaving)loader.hidden=true;}).catch(()=>{loader.querySelector('.app-loading-layer__status').textContent='Не удалось загрузить модель. Вернитесь на страницу зала.';});}
                    }
                    state.hashManaged=managesHash;
                    if(state.hashManaged)setGameHash(true);
                    startImmersion();
                    if(fromClick&&window.matchMedia('(pointer: coarse)').matches)enterNative();
                    scene.request();
                }catch{restore();}
            }
            state.open=open;
            expand.addEventListener('click',()=>{if(dialog.open&&dedicatedCourt)state.exit('close');else if(dialog.open)dialog.close();else open(true);});
            if(isCourtGameActive() && root===gameSceneRoot())open();
        }).catch(()=>{
            if(state.leaving)return;
            root.hidden=true;
            const loader=dedicatedCourt?.querySelector('[data-court-3d-loading]');
            if(loader)loader.querySelector('.app-loading-layer__status').textContent='Не удалось загрузить 3D-зал. Вернитесь на страницу зала.';
        }).finally(()=>{state.loading=false;});
    };
    state.load=load;
    const observer=new IntersectionObserver(entries=>{
        if(entries.some(entry=>entry.isIntersecting))load();
    },{rootMargin:'160px'});
    state.observer=observer;
    publicCourtScenes.set(root,state);
    if(dedicatedCourt)load();else observer.observe(root);
 });
 syncGameHash();
}
initPublicCourtScenes();
document.addEventListener('mskba:venue-schedule-replaced',initPublicCourtScenes);
window.addEventListener('hashchange',syncGameHash);
