// Resolve only an existing, locally rendered event pane. This does not grant
// participation or discussion access; the original server endpoints decide it.
export function resolveEventPane(panes,eventUrl,intent,baseUrl){
    if(!['discussion','confirmed','tentative'].includes(intent))return null;
    const safePath=value=>{
        try{
            if(typeof value!=='string'||!value.trim())return null;
            const url=new URL(value,baseUrl);
            return url.origin===new URL(baseUrl).origin&&!url.username&&!url.password
                && ['http:','https:'].includes(url.protocol)&&!url.search&&!url.hash?url.pathname:null;
        }catch{return null;}
    };
    const target=safePath(eventUrl);
    if(!target)return null;
    const matches=Array.from(panes).filter(pane=>safePath(pane.dataset.eventPageUrl)===target);
    if(matches.length!==1)return null;
    const pane=matches[0],id=Number(pane.dataset.venuePlayPane);
    return Number.isSafeInteger(id)&&id>0?pane:null;
}

// A click on a public event in a date outside the locally rendered event
// panes must not lose the visitor's chosen intent on the event page.
// Storage is single-use, path-scoped and expires; it is not authorization.
export function stageEventPreviewIntent(storage,eventUrl,intent,baseUrl,now=Date.now()){
    if(!['discussion','confirmed','tentative'].includes(intent))return false;
    try{
        const base=new URL(baseUrl),url=new URL(eventUrl,base);
        if(url.origin!==base.origin||url.username||url.password||url.search||url.hash||!/^\/events\/[^/]+\/?$/.test(url.pathname))return false;
        storage.setItem('mskba:event-preview-intent:'+url.pathname,JSON.stringify({intent,at:now}));
        return true;
    }catch{return false;}
}
export function consumeEventPreviewIntent(storage,path,now=Date.now()){
    if(typeof path!=='string'||!/^\/events\/[^/]+\/?$/.test(path))return null;
    try{
        const key='mskba:event-preview-intent:'+path,raw=storage.getItem(key);
        storage.removeItem(key);
        const value=JSON.parse(raw||'null');
        if(!value||!Number.isFinite(value.at)||value.at>now||now-value.at>20*60*1000||!['discussion','confirmed','tentative'].includes(value.intent))return null;
        return value.intent;
    }catch{return null;}
}
