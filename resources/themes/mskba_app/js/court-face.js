// All dimensions are local metres for a 1.85 m player.
const clamp=(x,a,b)=>Math.max(a,Math.min(x,b));
const smooth=x=>{x=clamp(x,0,1);return x*x*(3-2*x);};
const mix=(x,y,k)=>x+(y-x)*k;
let lastKey,lastFit,faceQueue=Promise.resolve();
export function fitOwner(style,figure,signal){const next=faceQueue.then(()=>signal.aborted?null:fitOne(style,figure,signal));faceQueue=next.catch(()=>null);return next;}
function fitOne(style,figure,signal){
    const refs=style.faceInputs;
    if(!refs||!globalThis.Worker||!globalThis.OffscreenCanvas)return Promise.resolve(null);
    const key=JSON.stringify([refs,style.generationId]);
    if(key===lastKey&&lastFit)return Promise.resolve(lastFit);
    return new Promise(resolve=>{
        if(signal.aborted)return resolve(null);
        const worker=new Worker('/js/mskba-face-v1.js');
        const finish=value=>{
            clearTimeout(timer);worker.terminate();
            signal.removeEventListener('abort',cancel);
            if(value){lastKey=key;lastFit=value;}
            resolve(value);
        };
        const cancel=()=>finish(null),timer=setTimeout(cancel,60000);
        signal.addEventListener('abort',cancel,{once:true});
        worker.onerror=cancel;
        worker.onmessage=({data})=>finish(data.front||data.avatar||data.sides?.length?data:null);
        let crop=null;
        if(figure){
            const canvas=document.createElement('canvas');canvas.width=288;canvas.height=360;
            const ctx=canvas.getContext('2d');ctx.fillStyle=figure.skin;ctx.fillRect(0,0,288,360);
            figure.draw(ctx,'head');crop=ctx.getImageData(0,0,288,360);
        }
        worker.postMessage({refs,crop});
    });
}
export function faceShape(fit,figure){
    const f=fit?.front||fit?.avatar;
    const profiles=fit?.sides||[];
    const side=(key,defaultValue=0)=>profiles.length?profiles.reduce((sum,p)=>sum+p[key],0)/profiles.length:defaultValue;
    const eye=f?.eye??clamp(.23-.233*(figure?.eye??.5),.095,.12);
    const spacing=f?.spacing??.034,nose=f?.nose??eye-.033;
    const mouth=Math.min(nose-.023,f?.mouth??.044),brow=Math.max(eye+.014,f?.brow??eye+.019);
    const noseWidth=f?.noseWidth??.019,lipWidth=f?.lipWidth??.029;
    const tip=mix(f?.relief??.023,side('relief',f?.relief??.023),.74),ear=profiles.find(p=>p.ear)?.ear;
    const uv=fit?.avatar;
    const sourceEye=uv?.uv[4]??figure?.eye??.50;
    const levels=[[-.003,uv?.uv[0]??.968],[mouth,uv?.uv[1]??sourceEye+.26],
        [nose,uv?.uv[3]??sourceEye+.14],[eye,sourceEye],[brow,uv?.uv[5]??sourceEye-.077],[.23,0]];
    const mapY=y=>{
        for(let i=1;i<levels.length;i++){
            const [a,u]=levels[i-1],[b,v]=levels[i];
            if(y<=b)return clamp(1-mix(u,v,clamp((y-a)/(b-a),0,1)),0,1);
        }
        return 1;
    };
    return {eye,spacing,brow,mouth,nose,ear,
        uv(x,y){
            const scale=uv?clamp(uv.eyeU/spacing,4.2,6.6):5.4;
            const k=smooth((.089-Math.abs(x))/.032);
            const u=mix(.5+x/.184,(uv?.centre??.5)+x*scale,k);
            const edge=smooth((Math.abs(x)-.052)/.032);
            return [clamp(u,.003,.997),mix(mapY(y),clamp((y+.003)/.233,0,1),edge)];
        },
        width(y,r){
            if(!f)return r;
            const chin=clamp(f.chin+.021,.047,.067);
            const jaw=clamp(f.jaw+.012,.064,.082);
            const target=y<.04?mix(chin,jaw,smooth((y-.003)/.037)):mix(jaw,f.temple+.007,smooth((y-.04)/.065));
            return mix(r,target,.52*smooth((y+.002)/.021)*(1-smooth((y-.125)/.065)));
        },
        depth(x,y,front){
            const bump=(u,v,s,t)=>Math.exp(-(((Math.abs(x)-u)/s)**2)-(((y-v)/t)**2));
            const ramp=smooth((y-brow)/.048);
            const forehead=(side('brow')+ramp*side('forehead'))*bump(0,brow+.023,.078,.049);
            const mid=(nose+eye)*.5;
            const ridge=(.010+.58*side('bridge'))*bump(0,mid,noseWidth*.61,.029);
            const bulb=(tip*.78)*bump(0,nose,noseWidth*.73,clamp((nose-(f?.base??nose-.010))*.94,.010,.016));
            const ala=.006*bump(noseWidth*.74,nose-.006,.007,.006);
            const nostril=-.004*bump(noseWidth*.46,nose-.009,.004,.003);
            const orbit=(-.008+.40*side('socket'))*bump(spacing,eye,.022,.014)
                +.004*bump(spacing,eye,.014,.006)+.006*bump(spacing,brow,.027,.009);
            const cheek=.007*bump(.049,eye-.022,.027,.018)-.003*bump(.059,mouth+.014,.021,.022);
            const lips=(.005+side('lips'))*bump(0,mouth,lipWidth,.014)
                +.003*bump(.007,mouth+.004,lipWidth*.54,.0035)+.004*bump(0,mouth-.005,lipWidth*.72,.004)
                -.002*bump(0,mouth,lipWidth,.002)-.002*bump(0,nose-.018,.004,.007);
            const jaw=(.004+side('chin'))*bump(0,.015,.039,.017)-.003*bump(0,mouth-.016,.028,.007);
            return front*(forehead+ridge+bulb+ala+nostril+orbit+cheek+lips+jaw);
        }
    };
}
// Refine only facial rows. Preserve the original neck ring and scalp.
export function refineHead(rows){
    const dense=[rows[0]];
    const tangent=(i,k)=>{
        const a=rows[Math.max(0,i-1)],b=rows[Math.min(rows.length-1,i+1)];
        return ((b[k]??0)-(a[k]??0))/(b[0]-a[0]);
    };
    for(let i=1;i<rows.length;i++){
        const a=rows[i-1],b=rows[i],dy=b[0]-a[0];
        const n=Math.ceil(dy/(b[0]<0?.006:b[0]<.16?.003:.005));
        for(let j=1;j<n;j++){
            const t=j/n,line=[a[0]+t*dy];
            for(let k=1;k<=3;k++){
                const v=mix(a[k]??0,b[k]??0,smooth(t));
                line.push(v+dy*t*(1-t)*((1-t)*tangent(i-1,k)-t*tangent(i,k)));
            }
            dense.push(line);
        }
        dense.push(b);
    }
    return dense;
}
