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
