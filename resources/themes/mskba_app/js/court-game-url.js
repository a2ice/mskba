// Dedicated /3d is the game. Legacy hash links retain camera preference.
export function isCourtGameHash(hash=location.hash){
    return /^#(?:game(?:[&?]view=[123])?|view=[123])$/.test(hash);
}
export function isDedicatedCourtGame(url=location){
    return /\/venues\/[^/]+\/courts\/[^/]+\/3d\/?$/.test(url.pathname??'');
}
export function isCourtGameActive(url=location){
    return isDedicatedCourtGame(url)||isCourtGameHash(url.hash);
}
function legacyView(hash){
    return Number(hash.match(/(?:^#|[&?])view=([123])$/)?.[1]??2)-1;
}
export function courtViewFromHash(hash=location.hash){
    if(isCourtGameHash(hash))return legacyView(hash);
    const saved=typeof history!=='undefined'?history.state?.courtView:null;
    return Number.isInteger(saved)&&saved>=0&&saved<=2?saved:1;
}
export function courtGameHash(mode=1){
    return mode===1?'#game':'#game&view='+(mode+1);
}
export function normalizeCourtGameUrl(url=location,h=history){
    if(!isDedicatedCourtGame(url)||!isCourtGameHash(url.hash))return false;
    h.replaceState({...h.state,courtView:legacyView(url.hash)},'',url.pathname+url.search);
    return true;
}
export function courtGameReturnPath(url=location){
    return url.pathname+url.search+(isDedicatedCourtGame(url)?'':courtGameHash(courtViewFromHash()));
}
export function setCourtViewHash(mode){
    if(isDedicatedCourtGame())history.replaceState({...history.state,courtView:mode},'',location.pathname+location.search);
    else if(isCourtGameHash())history.replaceState(history.state,'',location.pathname+location.search+courtGameHash(mode));
}
export function exitDedicatedCourt({scene,root,loader,returnUrl,navigate,leaveNative=()=>{}}){
    // Show the existing theme loader before freeing the current framebuffer.
    if(loader){loader.hidden=false;const label=loader.querySelector('.app-loading-layer__title');if(label)label.textContent='Возвращаемся в зал';const status=loader.querySelector('.app-loading-layer__status');if(status)status.textContent='';}
    root.style.visibility='hidden';
    leaveNative();
    scene?.dispose();
    navigate(returnUrl);
}
