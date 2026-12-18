export const kitColors={burgundy:'#902445',teal:'#087f83',street_black:'#18191d',mskba_light:'#e7edf4',city_night:'#382965'};
export const colorOptions=[['street_black','Чёрная'],['mskba_light','Светлая'],['city_night','Фиолетовая'],['burgundy','Бордовая'],['teal','Бирюзовая']];
export function outfit(style={}){
    const shirt=['regular','loose','under'].includes(style.court_top)?style.court_top:'jersey';
    const female=style.gender==='female';
    const chest=female?({small:-.014,large:.018,full:.018}[style.chest_volume]??0):0;
    return {
        shirt, chest, tee:shirt==='regular'||shirt==='loose', loose:shirt==='loose',
        fabric:/^#[0-9a-f]{6}$/i.test(style.statisticShirtColor??'')?style.statisticShirtColor:style.court_shirt==='black'?'#202126':'#f6f6f2',
        extra:style.court_shorts==='long'?.364*.15:0,
        number:style.court_number??'auto',
        color:kitColors[style.court_color]??null,
    };
}

// Shared by the team editor and the scene's individual bot / statistician forms.
// select returns a native select inside a label, as in court-game-live.
export function outfitFields(select,old={},gender=null,includeColor=true){
    const fields={};
    const pick=(key,label,options)=>fields[key]=select(label,options,old[key]??options[0][0]);
    if(includeColor)pick('court_color','Цвет формы',[['original','Исходный'],...colorOptions]);
    const top=pick('court_top','Верх',[['jersey','Майка'],['regular','Обычная футболка'],['loose','Свободная футболка'],['under','Футболка под майкой']]);
    const shirt=pick('court_shirt','Цвет футболки',[['white','Белая'],['black','Чёрная']]);
    const num=pick('court_number','Номер на майке',[['auto','Как на форме'],['show','С номером'],['hide','Без номера']]);
    pick('court_shorts','Шорты',[['standard','Обычные'],['long','Удлинённые (+15%)']]);
    const chest=pick('chest_volume','Размер груди',[['medium','2'],['small','1'],['large','3']]);
    for(const [key,input] of Object.entries(fields))input.dataset.outfitKey=key;
    if(old.chest_volume==='full')chest.value='large';
    function sync(){
        shirt.closest('label').hidden=top.value==='jersey';
        num.closest('label').hidden=['regular','loose'].includes(top.value);
        chest.closest('label').hidden=(gender?.value??old.gender)!=='female';
    }
    top.addEventListener('change',sync);
    gender?.addEventListener('change',sync);
    sync();
    const read=()=>Object.fromEntries(Object.entries(fields).filter(([key])=>key!=='chest_volume'||!chest.closest('label').hidden)
        .map(([key,node])=>[key,node.value]));
    read.dispose=()=>gender?.removeEventListener('change',sync);
    return read;
}

// Both the bench and the statistician may have an existing gender control.
// Call once per editor. Use the same nested prefix as the existing hat fields.
export function mountOutfitEditor(container, {record={},prefix='',gender=null,changed=()=>{}}={}){
    const group=document.createElement('fieldset');
    const legend=document.createElement('legend');
    legend.textContent='Форма в 3D-зале';
    group.append(legend);
    const select=(title,choices,value)=>{
        const label=document.createElement('label');
        label.textContent=title;
        const input=document.createElement('select');
        for(const [id,name] of choices)input.add(new Option(name,id));
        input.value=value;
        if(input.selectedIndex===-1)input.selectedIndex=0;
        label.append(input);
        group.append(label);
        return input;
    };
    const read=outfitFields(select,record,gender,true);
    const notify=()=>changed({...record,...read(),gender:gender?.value??record.gender});
    const assignNames=()=>{
        for(const input of group.querySelectorAll('select')){
            input.name=prefix?prefix+'['+input.dataset.outfitKey+']':input.dataset.outfitKey;
            input.disabled=input.dataset.outfitKey==='chest_volume'&&input.closest('label').hidden;
        }
    };
    const change=()=>{assignNames();notify();};
    assignNames();
    group.addEventListener('change',change);
    gender?.addEventListener('change',change);
    container.append(group);
    return {read,dispose(){
        gender?.removeEventListener('change',change);
        read.dispose();
        group.remove();
    }};
}

// Draw each attribute independently. Preserve the existing roster and guest height ranges.
export function randomBotBuild(gender,team=false,random=Math.random){
    const female=gender==='female';
    const [min,cut,max]=female?[170,180,184]:team?[172,190,210]:[180,190,200];
    const [lo,hi]=random()<.25?[cut,max]:[min,cut-1];
    const height=lo+Math.floor(random()*(hi-lo+1));
    const roll=random();
    const body=roll<.375?'slim':roll<.625?'normal':roll<.875?'athletic':'stocky';
    const weight=Math.round((height/100)**2*({slim:21,normal:23,athletic:25,stocky:28}[body]+random()*2-(female?2:0)));
    return {height,body,weight};
}
export function randomBotTone(random=Math.random){
    const tones=random()<.8?['light','warm','tan']:['brown','deep'];
    return tones[Math.floor(random()*tones.length)];
}

// One set of choices per hall entry. Only the resulting plain fields travel
// with each guest between the court, locker room, bench and individual editor.
export function warmupLooks(random=Math.random){
    const pick=values=>values[Math.floor(random()*values.length)];
    function deck(values){
        let remaining=[],last;
        return ()=>{
            if(!remaining.length)remaining=values.slice();
            const choices=remaining.length>1?remaining.filter(v=>v!==last):remaining;
            last=pick(choices);
            remaining.splice(remaining.indexOf(last),1);
            return last;
        };
    }
    const uniform=deck(colorOptions.map(([id])=>id));
    const top=deck(['jersey','under','regular','loose']);
    const tee=deck(['white','black']);
    const male=deck(['male_buzz','male_short','male_curls','male_bald']);
    const female=deck(['female_ponytail','female_short','female_bangs']);
    const hair=deck(['black','dark_brown','brown','blond','ginger']);
    const shorts=deck(['standard','long']);
    return gender=>{
        const court_top=top(),plain=court_top==='regular'||court_top==='loose';
        return {
            uniform:uniform(),court_top,court_shirt:plain?tee():pick(['white','black']),
            court_number:plain?'auto':pick(['show','show','hide']),court_shorts:shorts(),
            hairstyle:gender==='female'?female():male(),hair_color:hair(),
            facial_hair:gender==='female'||random()<.65?'none':pick(['mustache','goatee','short_beard']),
            skin_tone:randomBotTone(random),
            chest_volume:gender==='female'?pick(['small','medium','large']):'medium',
        };
    };
}
