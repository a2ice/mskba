const clamp=(v,a,b)=>Math.max(a,Math.min(b,v));
const finite=v=>v!==null&&v!==undefined&&v!==''&&Number.isFinite(Number(v));
const val=(v,def,min,max)=>finite(v)?clamp(Number(v),min,max):def;
export const numberOf=v=>v!=null&&/^\d{1,2}$/.test(String(v))?String(Number(v)).padStart(2,'0'):null;
export function normalizeMember(raw,team){
    if(!Number.isSafeInteger(Number(raw?.id))||Number(raw.id)<=0)return null;
    const a=raw.appearance??{},gender=a.gender==='female'?'female':a.gender==='male'?'male':null;
    const height=val(raw.height,gender==='female'?175:185,100,250);
    const weight=val(raw.weight,gender==='female'?65:80,25,250);
    const skills=Object.fromEntries(['three','mid','freeThrow','speed','handling','defense','stamina'].map(k=>[k,val(raw.skills?.[k],5,0,10)]));
    const portrait=typeof a.portrait==='string'&&(/^\/(?!\/)/.test(a.portrait)||/^https:\/\//.test(a.portrait))?a.portrait:null;
    return {virtualMember:true,memberId:Number(raw.id),name:String(raw.name??'Player').slice(0,100),number:numberOf(raw.number),starter:!!raw.starter,captain:!!raw.captain,team:'own',level:2,uniform:'same',height,weight,
        body:raw.body??'normal',jump:val(raw.build?.jump,85,30,200),build:raw.build,skills,
        appearance:{gender,skin_tone:a.skin_tone??'warm',hairstyle:a.hairstyle??(gender==='female'?'female_ponytail':'male_short'),hair_color:a.hair_color??'dark_brown',facial_hair:gender==='female'?'none':a.facial_hair??'none',chest_volume:['small','medium','large','full'].includes(a.chest_volume)?a.chest_volume:'medium',portrait,kit:team?.kit??null}};
}
export function organizeMembers(raw,team,viewerId,rng=Math.random){
    const seen=new Set([Number(viewerId)]),list=[];
    for(const item of raw??[]){const p=normalizeMember(item,team);if(p&&!seen.has(p.memberId)){seen.add(p.memberId);list.push(p);}}
    const shuffle=a=>{for(let i=a.length-1;i>0;i--){const j=Math.min(i,Math.floor(rng()*(i+1)));[a[i],a[j]]=[a[j],a[i]];}return a;};
    const used=new Set([numberOf(team?.number),...list.map(p=>p.number)]);
    for(const p of list)if(p.number===null){p.number=Array.from({length:99},(_,i)=>numberOf(i+1)).find(n=>!used.has(n))??'00';used.add(p.number);}
    return [...shuffle(list.filter(p=>p.starter)),...shuffle(list.filter(p=>!p.starter))];
}
export function createTeammateProgress(viewerId,storage){
    const key='mskba:court:teammate-progress:v1:'+viewerId;
    let rows={};try{rows=JSON.parse(storage?.getItem(key)??'{}')??{};}catch{}
    const kinds=['three','mid','freeThrow'];
    function skills(p){const v={...p.skills};for(const k of kinds)if(finite(rows[p.memberId]?.[k]))v[k]=val(rows[p.memberId][k],5,0,10);return v;}
    function recorder(p){
        let finished=false;
        return ({kind,cap,made})=>{
            if(finished||!kinds.includes(kind)||!Number.isInteger(cap)||cap<700||cap>950)return null;
            finished=true;const old=skills(p)[kind],delta=made?Math.round(100*950/cap):-Math.round(10*cap/950);
            const next=clamp(Math.round(old*1000)+delta,0,10000)/1000;
            rows[p.memberId]={...rows[p.memberId],[kind]:next};try{storage?.setItem(key,JSON.stringify(rows));}catch{}
            return skills(p);
        };
    }
    return {skills,recorder};
}
export function femaleTorsoRows(rows){
    // One extra cross-section follows the chest contour through clothing;
    // no additional mesh/material or per-frame animation work.
    const shaped=[];
    for(const row of rows){
        const prev=shaped.at(-1),y=.365;
        if(prev&&prev[0]<y&&row[0]>y){const t=(y-prev[0])/(row[0]-prev[0]);shaped.push([y,...[1,2,3].map(i=>(prev[i]??0)+((row[i]??0)-(prev[i]??0))*t)]);}
        shaped.push(row);
    }
    return shaped.map(([y,w,d,z=0])=>{const shoulder=Math.exp(-(((y-.47)/.105)**2)),waist=Math.exp(-(((y-.17)/.09)**2)),hips=Math.exp(-(((y-.035)/.10)**2));return [y,w*(1-.085*shoulder-.105*waist+.065*hips),d*(1-.055*waist),z];});}
export function femaleChestOffset(y,x,front,volume){if(front<=0)return 0;const n={small:1,medium:2,large:3,full:4}[volume]??2;return (.016+.010*n)*Math.exp(-(((y-.365)/.092)**2)-((Math.abs(x)-.080)/.072)**2)*front*front;}

// Compare against the displayed values: sliders can round or clamp stored data.
export function botChanges(initial,current){
    const changes={};
    for(const [key,value] of Object.entries(current)){
        if(key==='skills'){
            const skills=Object.fromEntries(Object.entries(value).filter(([k,v])=>initial.skills[k]!==v));
            if(Object.keys(skills).length)changes.skills=skills;
        }else if(value!==initial[key])changes[key]=value;
    }
    return changes;
}
export function mergeBotChanges(old,changes,defaultSkill){
    const config={...old,...changes};
    if(changes.skills||changes.level!==undefined){
        // Missing skills used to inherit the old difficulty, including free throws.
        const skills={...old.skills,...changes.skills};
        if(changes.level!==undefined){
            for(const key of ['mid','three','freeThrow','handling','defense','stamina','speed'])skills[key]??=defaultSkill;
        }
        config.skills=skills;
    }
    if(old.appearance){
        config.appearance={...old.appearance};
        for(const key of ['gender','skin_tone','hair_color','hairstyle','headwear','facial_hair','chest_volume','court_top','court_shirt','court_number','court_shorts']){
            if(key in changes)config.appearance[key]=changes[key];
        }
    }
    return config;
}
