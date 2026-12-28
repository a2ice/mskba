import '../css/venue-creator.css';
import { resolveVenueR5Dock } from './venue-creator-scroll.js';
import { saveVenueDraft, loadVenueDraft, clearVenueDraft, hasVenueDraft, draftCourtIndices, remapVenueFields } from './venue-creator-draft.js';

function mountVenueCreator(root) {
    const editing=root.hasAttribute('data-court-editor');
    const form = editing?root:root.querySelector('[data-venue-wizard]');
    if (!form) return;
    const studio = form.hasAttribute('data-venue-studio');
    const panels = [...form.querySelectorAll('[data-wizard-step]')];
    const nav = form.querySelector('[data-wizard-nav]');
    const tabs = [...(nav?.querySelectorAll('[data-wizard-go]')||[])];
    const back = form.querySelector('[data-wizard-back]');
    const next = form.querySelector('[data-wizard-next]');
    const submit = form.querySelector('[data-venue-submit]');
    const count = form.querySelector('[data-wizard-count]');
    const status = form.querySelector('[data-venue-create-status]');
    const sticky = root.querySelector('[data-scene-sticky]');
    const hero = root.querySelector('.venue-landing__hero');
    const list = form.querySelector('[data-court-list]');
    const stage = root.querySelector('[data-stage]');
    const heroAnchor = root.querySelector('[data-hero-anchor]');
    const previewAnchor = root.querySelector('[data-preview-anchor]');
    const zonePicker = root.querySelector('[data-preview-zone]');
    const expandButton = root.querySelector('[data-preview-expand]');
    const cameraAngle = root.querySelector('[data-camera-angle]');
    const cameraAuto = root.querySelector('[data-camera-auto]');
    const placeholder = root.querySelector('[data-court-placeholder]');
    const bonus = root.querySelector('[data-hero-bonus]');
    const surfaceTints = {parquet:'#ffffff',sports_pvc:'#7eafbd',rubber:'#728f8e',rubber_crumb:'#aa6654',asphalt:'#6e7278',concrete:'#c0c0c0',acrylic:'#438c80',other:'#bdbdbd'};
    const colorKeys = ['surfaceColor','lineColor','keyColor','centerColor','mountColor','backboardTargetColor','wallColor','threePointColor','keyLineColor','innerMarkingColor'];
    let expanded = false, manualCamera = false;

    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    let step = 0, furthest = 0, row = null, scene = null, lastGeometry = '', timer, scrollFrame = 0;
    let pinned = false, viewProgress = 0, restoredPhoto = null, savingDraft = false;
    const authTrigger = form.querySelector('[data-venue-auth-trigger]');
    const authenticated = () => document.querySelector('meta[name="mskba-authenticated"]')?.content === '1';
    const returnPath = location.pathname + location.search;

    const rows = () => [...list.querySelectorAll('[data-court-entry]')];
    const get = (name, context = form) => context.querySelector('[name="'+name+'"]');
    const courtField = (field, entry = row) => {
        const el = entry?.querySelector('[name$="['+field+']"]');
        return el?.type==='radio' ? entry.querySelector('[name$="['+field+']"]:checked') : el;
    };
    const selected = el => el?.selectedOptions?.[0]?.textContent?.trim() || (el?.type==='radio'?el.closest('label')?.textContent?.trim():el?.value) || '';
    const value = el => el?.value?.trim() || '';
    const amenity = (alias, entry = row) => !!entry?.querySelector('[data-amenity-alias="'+alias+'"] input:checked');
    const active = () => row && list.contains(row) ? row : (row = rows()[0]);
    const visualField = (field, entry = active()) => entry?.querySelector('[name$="[visual_settings]['+field+']"]:not([type=hidden])');
    const visualValue = (field, entry, fallback) => visualField(field,entry)?.value || fallback;
    const visualFlag = (field, entry) => !!visualField(field,entry)?.checked;
    const wallIds = ['long_1','long_2','end_1','end_2'];
    const bannerUrls = new Map();
    const nestedValue = (entry, path, fallback='') =>
        entry?.querySelector('[name$="[visual_settings]'+path+'"]')?.value || fallback;
    const wallConfig = entry => Object.fromEntries(wallIds.map(id=>{
        const prefix='[walls]['+id+']';
        return [id,{mode:nestedValue(entry,prefix+'[mode]',id==='long_1'?'single':'inherit'),
            bottomColor:nestedValue(entry,prefix+'[bottom_color]','#b9c6c7'),
            topColor:nestedValue(entry,prefix+'[top_color]','#f2f2ef'),
            bottomPercent:Number(nestedValue(entry,prefix+'[bottom_percent]',40))}];
    }));
    function bannerUrl(input) {
        const file=input?.files?.[0];
        if(!file)return input?.dataset.existingUrl||'';
        if(file.size>5*1024*1024 || !['image/jpeg','image/png','image/webp'].includes(file.type)) return '';
        const previous=bannerUrls.get(input);
        if(previous?.file===file)return previous.url;
        if(previous)URL.revokeObjectURL(previous.url);
        const url=URL.createObjectURL(file);
        bannerUrls.set(input,{file,url});
        return url;
    }
    function cleanupBannerUrls() {
        for(const [input,item] of bannerUrls){
            if(!form.contains(input)||input.files?.[0]!==item.file){
                URL.revokeObjectURL(item.url);bannerUrls.delete(input);
            }
        }
    }
    window.addEventListener('pagehide',e=>{
        if(!e.persisted){for(const item of bannerUrls.values())URL.revokeObjectURL(item.url);bannerUrls.clear();}
    });
    function bannerConfig(entry,factor) {
        const read=(key,fallback)=>nestedValue(entry,'[banner]['+key+']',fallback);
        const mode=read('mode','none');
        if(mode==='none')return null;
        let event=null;try{event=JSON.parse(entry.querySelector('[data-banner-event-picker]')?.selectedOptions[0]?.dataset.eventContent??'null');}catch{}
        return {mode,event,hasMore:entry.querySelector('[data-banner-event-picker]')?.dataset.hasMore==='1',wall:read('wall','long_1'),width:Number(read('width_meters',4))*factor,
            height:Number(read('height_meters',1)),bottom:read('bottom_meters','')===''?null:Number(read('bottom_meters',0)),text:read('text',''),
            backgroundMode:read('background_mode','solid'),background:read('background_color','#ffffff'),textColor:read('text_color','#18212b'),
            url:mode==='image'?bannerUrl(entry.querySelector('[data-banner-file]')):''};
    }
    function informationTableConfig(entry){
        if(!entry.querySelector('[data-table-enabled]')?.checked)return null;
        const read=(key,fallback)=>nestedValue(entry,'[information_table]['+key+']',fallback);
        const mode=read('flyer_mode','none');let leaflets=[];
        if(mode==='events'){
            try{leaflets=JSON.parse(entry.querySelector('[data-flyer-items]')?.textContent??'[]');}catch{}
            const id=entry.querySelector('[data-flyer-picker]')?.value;
            if(id)leaflets=leaflets.filter(item=>item.id===id);
        }else if(mode==='text'&&String(read('flyer_title','')).trim()){
            leaflets=[{id:'custom',kind:'text',title:String(read('flyer_title','')).trim(),text:String(read('flyer_text','')).trim(),time:'',court:null}];
        }
        return {wall:read('wall','long_1'),position:Number(read('position_percent',50)),statistic:!!entry.querySelector('[data-table-statistic]')?.checked,appearance_fixed:String(read('appearance_fixed','0'))==='1',face_variant:Number(read('face_variant',0)),shirt_color:read('shirt_color',''),height:Number(read('height',170)),weight:Number(read('weight',60)),skin_tone:read('skin_tone','warm'),hair_color:read('hair_color','dark_brown'),hairstyle:read('hairstyle','female_ponytail'),facial_hair:read('facial_hair','none'),gender:read('gender','female'),court_color:read('court_color',''),court_top:read('court_top',''),court_shirt:read('court_shirt',''),court_number:read('court_number',''),court_shorts:read('court_shorts',''),chest_volume:read('chest_volume',''),headwear:read('headwear','auto'),context:read('context','event'),leaflets};
    }
    function scoreboardConfig(entry,factor){
        if(!entry.querySelector('[data-scoreboard-enabled]')?.checked)return null;
        const read=(key,fallback)=>nestedValue(entry,'[scoreboard]['+key+']',fallback);
        return {wall:read('wall','end_1'),width:Number(read('width_meters',2.4))*factor,height:Number(read('height_meters',1.2)),
            bottom:Number(read('bottom_meters',4)),position:Number(read('position_percent',50))};
    }
    function logoConfig(entry,factor){
        if(!entry.querySelector('[data-logo-enabled]')?.checked)return null;
        const read=(key,fallback)=>nestedValue(entry,'[center_logo]['+key+']',fallback);
        return {diameter:Number(read('circle_size',3.6))*factor,scale:Number(read('logo_scale',100))/100,
            rotation:Number(read('rotation_deg',0)),backgroundMode:read('background_mode','transparent'),
            background:read('background_color','#ffffff'),overflow:!!entry.querySelector('input[type=checkbox][name$="[center_logo][allow_overflow]"]')?.checked,
            url:bannerUrl(entry.querySelector('[data-logo-file]'))};
    }
    if(studio) root.addEventListener('venue-creator:inspect',e=>{if(typeof e.detail==='function')e.detail(scene?.inspect());});
    const geometrySignature = cfg => JSON.stringify(Object.fromEntries(Object.entries(cfg).filter(([key])=>!colorKeys.includes(key))));
    const readAdjacent=(host,indoor=true)=>{
        if(!host)return null;
        const read=(key,fallback)=>host.querySelector('[name$="['+key+']"]:not([type=hidden])')?.value||fallback;
        const checked=key=>!!host.querySelector('input[type=checkbox][name$="['+key+']"]')?.checked;
        return {mode:read('mode',indoor?'room':'outdoor'),showOverview:checked('show_overview'),
            fence:checked('fence_enabled'),fenceOffset:Number(read('fence_offset_meters',4)),
            fenceHeight:Number(read('fence_height_meters',2.5)),fencePosition:read('fence_position','front')};
    };
    const syncAdjacent=(host,enabled)=>{
        if(!host)return;
        host.hidden=!enabled;
        for(const field of host.querySelectorAll('input,select,textarea'))field.disabled=!enabled;
        const mode=host.querySelector('[data-adjacent-mode]')?.value;
        const fence=!!host.querySelector('[data-adjacent-fence]')?.checked;
        for(const [selector,visible] of [['[data-adjacent-overview]',enabled&&mode!=='none'],
            ['[data-adjacent-outdoor]',enabled&&mode==='outdoor'],
            ['[data-adjacent-fence-option]',enabled&&mode==='outdoor'&&fence]]){
            for(const section of host.querySelectorAll(selector)){section.hidden=!visible;for(const field of section.querySelectorAll('input,select'))field.disabled=!visible;}
        }
    };
    function syncVisual(entry) {
        const indoor = courtField('environment',entry)?.value === 'indoor';
        const half = courtField('hoops_count',entry)?.value === '1';
        const marking = courtField('marking_condition',entry)?.value || 'good';
        const mount = visualField('mount',entry);
        if(mount){
            for(const opt of mount.options)opt.disabled=!indoor&&['ceiling','wall'].includes(opt.value);
            if(!indoor&&['ceiling','wall'].includes(mount.value))mount.value='fixed';
        }
        for(const label of entry.querySelectorAll('[data-indoor-field]')){
            label.hidden=!indoor;
            for(const field of label.querySelectorAll('input,select'))field.disabled=!indoor;
        }
        const conditional=(selector,enabled)=>{
            for(const host of entry.querySelectorAll(selector)){
                host.hidden=!enabled;
                for(const field of host.querySelectorAll('input,select,textarea'))field.disabled=!enabled;
            }
        };
        for(const wall of entry.querySelectorAll('[data-wall-group]')){
            const mode=wall.querySelector('[data-wall-mode]').value;
            for(const host of wall.querySelectorAll('[data-wall-bottom],[data-wall-two]')){
                const enabled=indoor&&mode!=='inherit'&&(!host.hasAttribute('data-wall-two')||mode==='two');
                host.hidden=!enabled;
                for(const field of host.querySelectorAll('input'))field.disabled=!enabled;
            }
            const percent=wall.querySelector('input[type=range]');
            wall.querySelector('[data-wall-percent]').textContent=percent.value+'%';
        }
        const logoEnabled=!!entry.querySelector('[data-logo-enabled]')?.checked;
        conditional('[data-logo-option]',logoEnabled);
        conditional('[data-logo-solid]',logoEnabled&&nestedValue(entry,'[center_logo][background_mode]','transparent')==='solid');
        const logoFile=entry.querySelector('[data-logo-file]');
        if(logoFile){
            logoFile.required=logoEnabled&&!logoFile.dataset.existingUrl&&(!editing||form.querySelector('[name=save_visual_configuration]').checked);
            const file=logoFile.files?.[0];
            logoFile.setCustomValidity(file&&file.size>5*1024*1024?'Размер логотипа не должен превышать 5 МБ.':
                file&&!['image/jpeg','image/png','image/webp'].includes(file.type)?'Выберите PNG, WebP или JPEG.':'');
        }
        const diameter=entry.querySelector('input[name$="[center_logo][circle_size]"]');
        const scale=Number(nestedValue(entry,'[center_logo][logo_scale]',100))/100;
        const overflow=entry.querySelector('input[type=checkbox][name$="[center_logo][allow_overflow]"]')?.checked;
        const dim=dimensions(entry);
        if(diameter)diameter.setCustomValidity(logoEnabled&&dim.valid&&Number(diameter.value)*(overflow?Math.max(1,scale):1)>Math.min(dim.L,dim.W)?'Размер логотипа превышает размеры игровой зоны.':'');
        const angle=entry.querySelector('[data-logo-angle]');
        if(angle)angle.textContent=nestedValue(entry,'[center_logo][rotation_deg]',0);
        const tableEnabled=indoor&&!!entry.querySelector('[data-table-enabled]')?.checked;
        const statisticEnabled=tableEnabled&&!!entry.querySelector('[data-table-statistic]')?.checked;
        conditional('[data-table-option]',tableEnabled);
        const flyerMode=entry.querySelector('[data-flyer-mode]')?.value??'none';
        conditional('[data-flyer-events]',tableEnabled&&flyerMode==='events');
        conditional('[data-flyer-text]',tableEnabled&&flyerMode==='text');
        conditional('[data-statistic-option]',statisticEnabled);
        const statisticFemale=entry.querySelector('[data-statistic-gender]')?.value!=='male';
        const statisticHair=entry.querySelector('[data-statistic-hairstyle]');
        if(statisticHair){
            for(const option of statisticHair.options){
                option.disabled=statisticFemale?!option.value.startsWith('female_'):!option.value.startsWith('male_');
                option.hidden=option.disabled;
            }
            if(statisticHair.selectedOptions[0]?.disabled)statisticHair.value=statisticFemale?'female_ponytail':'male_short';
        }
        conditional('[data-statistic-beard]',statisticEnabled&&!statisticFemale);
        const statisticBeard=entry.querySelector('[data-statistic-beard] select');
        if(statisticFemale&&statisticBeard)statisticBeard.value='none';
        for(const output of entry.querySelectorAll('[data-statistic-value]')){
            const input=entry.querySelector('input[name$="[information_table]['+output.dataset.statisticValue+']"]');
            if(input)output.textContent=input.value;
        }
        conditional('[data-statistic-advertising]',statisticEnabled&&entry.querySelector('[data-statistic-context]')?.value==='advertising');
        const tablePosition=entry.querySelector('[data-table-position]');
        if(tablePosition)tablePosition.textContent=nestedValue(entry,'[information_table][position_percent]',50)+'%';
        const bannerMode=entry.querySelector('[data-banner-mode]')?.value||'none';
        conditional('[data-banner-enabled]',indoor&&bannerMode!=='none');
        conditional('[data-banner-text]',indoor&&bannerMode==='text');
        conditional('[data-banner-text-color]',indoor&&['text','event'].includes(bannerMode));
        conditional('[data-banner-event]',indoor&&bannerMode==='event');
        conditional('[data-banner-image]',indoor&&bannerMode==='image');
        conditional('[data-banner-solid]',indoor&&bannerMode!=='none'&&nestedValue(entry,'[banner][background_mode]','solid')==='solid');
        const banner=entry.querySelector('[data-banner-group]');
        const image=banner?.querySelector('[data-banner-file]');
        const text=banner?.querySelector('input[name$="[text]"]');
        if(image){
            image.required=indoor&&bannerMode==='image'&&!image.dataset.existingUrl&&(!editing||form.querySelector('[name=save_visual_configuration]').checked);
            const file=image.files?.[0];
            image.setCustomValidity(file&&file.size>5*1024*1024?'Размер изображения не должен превышать 5 МБ.':
                file&&!['image/jpeg','image/png','image/webp'].includes(file.type)?'Выберите JPEG, PNG или WebP.':'');
        }
        if(text)text.required=indoor&&bannerMode==='text';
        const bw=banner?.querySelector('input[name$="[width_meters]"]');
        const bh=banner?.querySelector('input[name$="[height_meters]"]');
        const long=nestedValue(entry,'[banner][wall]','long_1').startsWith('long_');
        const d=dimensions(entry);
        const width=long?d.L:d.W;
        let height=Number(courtField('ceiling_height_meters',entry)?.value)||0;
        if(long&&height&&entry.querySelector('input[type=checkbox][name$="[window_sides]['+nestedValue(entry,'[banner][wall]','long_1')+']"]')?.checked)height=Number(visualValue('window_sill',entry,0));
        if(bw){
            bw.required=indoor&&bannerMode!=='none';
            bw.setCustomValidity(d.valid&&Number(bw.value)>width?'Ширина баннера превышает длину стены.':'');
        }
        if(bh){
            bh.required=indoor&&bannerMode!=='none';
            bh.setCustomValidity(height&&Number(bh.value)>height?'Высота баннера превышает свободную высоту стены.':'');
        }
        const bannerBottom=banner?.querySelector('input[name$="[bottom_meters]"]');
        if(bannerBottom)bannerBottom.setCustomValidity(indoor&&bannerMode!=='none'&&bannerBottom.value!==''&&height&&Number(bannerBottom.value)+Number(bh?.value)>height+1e-6?'Верхний край баннера выше свободной части стены.':'');
        const scoreboardEnabled=indoor&&!!entry.querySelector('[data-scoreboard-enabled]')?.checked;
        conditional('[data-scoreboard-option]',scoreboardEnabled);
        const sb=entry.querySelector('[data-scoreboard-group]');
        const sf=key=>sb?.querySelector('[name$="['+key+']"]');
        const swall=sf('wall')?.value||'end_1',slong=swall.startsWith('long_');
        const ceilingHeight=Number(courtField('ceiling_height_meters',entry)?.value)||0;
        const sh=slong&&entry.querySelector('input[type=checkbox][name$="[window_sides]['+swall+']"]')?.checked?Number(visualValue('window_sill',entry,0)):ceilingHeight;
        sf('width_meters')?.setCustomValidity(scoreboardEnabled&&d.valid&&Number(sf('width_meters').value)>(slong?d.L:d.W)?'Табло шире стены.':'');
        sf('bottom_meters')?.setCustomValidity(scoreboardEnabled&&sh&&Number(sf('bottom_meters').value)+Number(sf('height_meters').value)>sh+1e-6?'Табло выше свободной части стены.':'');
        const sbOutput=sb?.querySelector('[data-scoreboard-position]');
        if(sbOutput)sbOutput.textContent=(sf('position_percent')?.value||50)+'%';
        if(editing){
            for(const label of entry.querySelectorAll('[data-applicability]')){
                const valid=['all',courtField('environment',entry)?.value].includes(label.dataset.applicability);
                label.hidden=!valid;
                label.querySelector('input').disabled=!valid;
            }
        }
        conditional('[data-net-type]',amenity('hoop-nets',entry));
        conditional('[data-bench-position]',amenity('benches',entry)||amenity('team-benches',entry));
        for(const side of ['long_1','long_2']){
            const count=Number(nestedValue(entry,'[side_hoops]['+side+'][count]',0));
            for(const host of entry.querySelectorAll('[data-side-hoop-position="'+side+'"]')){
                const enabled=indoor&&Number(host.dataset.hoopIndex)<count;
                host.hidden=!enabled;
                const field=host.querySelector('input');field.disabled=!enabled;
                field.placeholder=count?((Number(host.dataset.hoopIndex)+.5)*100/count).toFixed(1):'';
            }
        }
        for(const side of ['end_1','end_2']){
            const enabled=indoor&&!!entry.querySelector('input[type=checkbox][name$="[protection_nets]['+side+']"]')?.checked;
            for(const host of entry.querySelectorAll('[data-net-settings="'+side+'"]')){
                host.hidden=!enabled;
                // Keep custom dimensions when an indoor net is temporarily turned off.
                for(const field of host.querySelectorAll('input,select'))field.disabled=!indoor;
            }
        }
        const seatsEnabled=amenity('benches',entry)||amenity('team-benches',entry);
        conditional('[data-seat-frame-color]',seatsEnabled&&visualValue('seat_color_mode',entry,'two')==='two');
        for(const side of wallIds){
            const type=nestedValue(entry,'[bench_sides]['+side+'][type]','inherit');
            const enabled=entry.querySelector('input[type=checkbox][name$="[bench_sides]['+side+'][enabled]"]')?.checked;
            conditional('[data-chair-side="'+side+'"]',seatsEnabled&&enabled&&(type==='inherit'?visualValue('seat_type',entry,'bench'):type)==='chair');
        }
        for(const [color,flag] of [['three_point_color','three_point'],['key_line_color','key_marking']]){
            const enabled=marking!=='none'&&visualFlag(flag,entry);
            conditional('[data-marking-mode="'+color+'"]',enabled);
            conditional('[data-marking-color="'+color+'"]',enabled&&visualValue(color+'_mode',entry,'inherit')==='custom');
        }
        conditional('[data-free-throw-inner]',marking!=='none'&&visualFlag('key_marking',entry));
        conditional('[data-inner-marking]',marking!=='none');
        const innerEnabled=marking!=='none'&&visualValue('inner_marking',entry,'none')!=='none';
        conditional('[data-inner-marking-option]',innerEnabled);
        for(const [key,max] of [['inner_marking_length',d.L],['inner_marking_width',d.W]]){
            const field=visualField(key,entry);
            if(field){field.required=innerEnabled;field.setCustomValidity(innerEnabled&&d.valid&&Number(field.value)>max?'Разметка превышает размеры игровой зоны.':'');}
        }
        conditional('[data-passage-list]',indoor);
        for(const slot of entry.querySelectorAll('[data-passage-slot]')){
            const type=slot.querySelector('[data-passage-type]').value;
            const sign=slot.querySelector('[data-passage-sign]').value;
            const active=indoor&&type!=='none';
            for(const [selector,enabled] of [['[data-passage-option]',active],['[data-passage-target]',active&&type==='passage'],['[data-passage-icon]',active&&['icon','both'].includes(sign)],['[data-passage-text]',active&&['text','both'].includes(sign)],['[data-passage-font]',active&&['text','both','hours'].includes(sign)],['[data-passage-color-mode]',active&&!!slot.querySelector('input[type=checkbox][name$="[has_door]"]')?.checked],['[data-passage-color]',active&&!!slot.querySelector('input[type=checkbox][name$="[has_door]"]')?.checked&&slot.querySelector('[data-door-color-mode]')?.value==='custom']]){
                for(const host of slot.querySelectorAll(selector)){host.hidden=!enabled;for(const field of host.querySelectorAll('input,select,textarea'))field.disabled=!enabled;}
            }
            syncAdjacent(slot.querySelector('[data-adjacent-area]'),active&&['exit','passage'].includes(type));
        }
        const entranceAvailable=indoor||amenity('fence',entry);
        conditional('[data-entrance-toggle]',entranceAvailable);
        const entranceEnabled=entranceAvailable&&!!entry.querySelector('[data-entrance-enabled]')?.checked;
        conditional('[data-entrance-option]',entranceEnabled);
        syncAdjacent(entry.querySelector('[data-adjacent-primary]'),entranceEnabled);
        const entranceDoor=entranceEnabled&&!!entry.querySelector('input[type=checkbox][name$="[entrance][has_door]"]')?.checked;
        const entranceColor=entry.querySelector('[name$="[entrance][door_color]"]');
        const entranceColorMode=entry.querySelector('[data-door-color]')?.previousElementSibling?.querySelector('[data-door-color-mode]');
        if(entranceColorMode)entranceColorMode.disabled=!entranceDoor;
        conditional('[data-door-color]',entranceDoor&&entranceColorMode?.value==='custom');
        const signMode=nestedValue(entry,'[entrance][sign_mode]','none');
        conditional('[data-door-sign-icon]',entranceEnabled&&['icon','both'].includes(signMode));
        conditional('[data-door-sign-text]',entranceEnabled&&['text','both'].includes(signMode));
        conditional('[data-door-sign-font]',entranceEnabled&&['text','both','hours'].includes(signMode));
        const entranceLong=nestedValue(entry,'[entrance][wall]','long_1').startsWith('long_');
        const entranceWidth=entry.querySelector('input[name$="[entrance][width_meters]"]');
        const entranceHeight=entry.querySelector('input[name$="[entrance][height_meters]"]');
        const entranceMaxHeight=indoor?(Number(courtField('ceiling_height_meters',entry)?.value)||0):2.6;
        if(entranceWidth){entranceWidth.required=entranceEnabled;entranceWidth.setCustomValidity(entranceEnabled&&d.valid&&Number(entranceWidth.value)>(entranceLong?d.L:d.W)?'Ширина входа превышает длину выбранной стороны.':'');}
        if(entranceHeight){entranceHeight.required=entranceEnabled;entranceHeight.setCustomValidity(entranceEnabled&&entranceMaxHeight&&Number(entranceHeight.value)>entranceMaxHeight?'Высота входа превышает высоту стены или ограждения.':'');}
        const openings=[];
        if(entranceEnabled)openings.push({wall:nestedValue(entry,'[entrance][wall]','long_1'),field:entranceWidth});
        if(indoor)for(const slot of entry.querySelectorAll('[data-passage-slot]')){
            const field=slot.querySelector('[name$="[width_meters]"]');
            if(field)field.setCustomValidity('');
            if(slot.querySelector('[data-passage-type]')?.value!=='none')openings.push({wall:slot.querySelector('[name$="[wall]"]').value,field});
        }
        let warning='';
        if(indoor&&d.valid)for(const wall of wallIds){
            const same=openings.filter(o=>o.wall===wall&&o.field);
            const span=wall.startsWith('long_')?d.L:d.W;
            if(same.length&&same.reduce((sum,o)=>sum+Number(o.field.value),0)+Math.max(0,same.length-1)*.12>span+.8+1e-6){
                warning='На одной из стен не помещаются все проёмы. Уменьшите ширину или измените стену.';
                for(const o of same)o.field.setCustomValidity(warning);
            }
        }
        const warningEl=entry.querySelector('[data-passage-warning]');
        if(warningEl){warningEl.hidden=!warning;warningEl.textContent=warning;}
        const entranceOutput=entry.querySelector('[data-entrance-position]');
        if(entranceOutput)entranceOutput.textContent=nestedValue(entry,'[entrance][position_percent]',50)+'%';
        const disabled = {line_color:marking==='none',three_point:marking==='none',key_marking:marking==='none',
            key_fill:marking==='none'||!visualFlag('key_marking',entry),
            key_color:marking==='none'||!visualFlag('key_marking',entry)||!visualFlag('key_fill',entry),
            center_circle:half||marking==='none',center_color:half||marking==='none'||visualValue('center_circle',entry,'outline')!=='filled'};
        for(const [key,state] of Object.entries(disabled)){
            const field=visualField(key,entry);
            if(field)field.disabled=state;
        }
    }

    const dimensions = (entry = active()) => {
        const length = entry?.querySelector('[data-court-length]');
        const width = entry?.querySelector('[data-court-width]');
        const L = Number(length?.value), W = Number(width?.value);
        const known = !!length?.value && !!width?.value;
        return {L,W,known,valid:known && L>=1 && L<=200 && W>=1 && W<=200};
    };
    function config() {
        const entry = active();
        const half = courtField('hoops_count',entry)?.value === '1';
        const d = dimensions(entry);
        let L=d.valid?d.L:half?14:28, W=d.valid?d.W:15;
        // Limit geometry complexity without changing submitted dimensions.
        const factor = Math.min(1,60/Math.max(L,W));
        L=Math.max(1,L*factor); W=Math.max(1,W*factor);
        const indoor = courtField('environment',entry)?.value==='indoor';
        const surface = courtField('surface_type',entry)?.value || 'other';
        const marking = courtField('marking_condition',entry)?.value || 'good';
        return {half,L,W,known:d.known,valid:true,indoor,surface,marking,centerLogo:logoConfig(entry,factor),
            ceiling:indoor?(Number(courtField('ceiling_height_meters',entry)?.value)||7.5):7.5,
            entrance:(indoor||amenity('fence',entry))&&entry.querySelector('[data-entrance-enabled]')?.checked?{
                wall:nestedValue(entry,'[entrance][wall]','long_1'),
                width:(Number(nestedValue(entry,'[entrance][width_meters]',1.2))||1.2)*factor,
                height:Number(nestedValue(entry,'[entrance][height_meters]',2.1))||2.1,
                position:Number(nestedValue(entry,'[entrance][position_percent]',50)),
                type:'exit',hasDoor:!!entry.querySelector('input[type=checkbox][name$="[entrance][has_door]"]')?.checked,
                adjacent:readAdjacent(entry.querySelector('[data-adjacent-primary]'),indoor),
                doorSwing:nestedValue(entry,'[entrance][door_swing]','auto'),
                doorColor:entry.querySelector('[name$="[entrance][door_color]"]:not(:disabled)')?.value||null,
                sign:{mode:nestedValue(entry,'[entrance][sign_mode]','none'),icon:nestedValue(entry,'[entrance][sign_icon]','info'),
                    text:nestedValue(entry,'[entrance][sign_text]',''),fontSize:Number(nestedValue(entry,'[entrance][sign_font_size]',28))}
            }:null,
            passages:indoor?[...entry.querySelectorAll('[data-passage-slot]')].map(slot=>{
                const read=(key,fallback)=>slot.querySelector('[name$="['+key+']"]:not([type=hidden])')?.value||fallback;
                return {type:read('type','none'),wall:read('wall','long_1'),width:Number(read('width_meters',1.2))*factor,height:Number(read('height_meters',2.1)),
                    position:Number(read('position_percent',50)),hasDoor:!!slot.querySelector('input[type=checkbox][name$="[has_door]"]')?.checked,
                    adjacent:['exit','passage'].includes(read('type','none'))?readAdjacent(slot.querySelector('[data-adjacent-area]'),true):null,
                    doorSwing:read('door_swing','auto'),
                    doorColor:slot.querySelector('[name$="[door_color]"]:not(:disabled)')?.value||null,
                    sign:{mode:read('sign_mode','none'),icon:read('sign_icon','info'),text:read('sign_text',''),fontSize:Number(read('sign_font_size',28))}};
            }).filter(p=>p.type!=='none'):[],
            surfaceColor:visualValue('surface_color',entry,surfaceTints[surface]||'#bdbdbd'),
            lineColor:visualValue('line_color',entry,'#ffffff'),keyColor:visualValue('key_color',entry,'#a96a42'),
            threePointColor:visualValue('three_point_color_mode',entry,'inherit')==='custom'?visualValue('three_point_color',entry,'#ffffff'):visualValue('line_color',entry,'#ffffff'),
            keyLineColor:visualValue('key_line_color_mode',entry,'inherit')==='custom'?visualValue('key_line_color',entry,'#ffffff'):visualValue('line_color',entry,'#ffffff'),
            freeThrowInner:visualValue('free_throw_inner',entry,'solid'),
            innerMarking:visualValue('inner_marking',entry,'none'),
            innerMarkingColor:visualValue('inner_marking_color',entry,'#d63b35'),
            innerMarkingLength:(Number(visualValue('inner_marking_length',entry,18))||18)*factor,
            innerMarkingWidth:(Number(visualValue('inner_marking_width',entry,9))||9)*factor,
            centerColor:visualValue('center_color',entry,'#a96a42'),mountColor:visualValue('mount_color',entry,'#40525c'),backboardTargetColor:visualValue('backboard_target_color',entry,'#ffffff'),
            wallColor:visualValue('wall_color',entry,'#b9c6c7'),walls:indoor?wallConfig(entry):null,banner:indoor?bannerConfig(entry,factor):null,scoreboard:indoor?scoreboardConfig(entry,factor):null,informationTable:indoor?informationTableConfig(entry):null,mount:visualValue('mount',entry,'fixed'),
            board:visualValue('board',entry,'glass'),padding:visualFlag('padding',entry),
            keyFill:marking!=='none'&&visualFlag('key_marking',entry)&&visualFlag('key_fill',entry),
            keyMarking:marking!=='none'&&visualFlag('key_marking',entry),
            threePoint:marking!=='none'&&visualFlag('three_point',entry),
            centerCircle:half||marking==='none'?'none':visualValue('center_circle',entry,'outline'),
            seatType:visualValue('seat_type',entry,'bench'),
            seatColorMode:visualValue('seat_color_mode',entry,'two'),
            seatColor:visualValue('seat_color',entry,visualValue('seat_type',entry,'bench')==='chair'?'#171717':'#9f7753'),
            seatFrameColor:visualValue('seat_frame_color',entry,visualValue('seat_type',entry,'bench')==='chair'?'#171717':'#b9c0c5'),
            rollColor:visualValue('roll_color',entry,'#66757c'),
            sideHoops:indoor?Object.fromEntries(['long_1','long_2'].map(side=>[side,{
                count:Number(nestedValue(entry,'[side_hoops]['+side+'][count]',0)),
                positions:Array.from({length:3},(_,i)=>{const v=nestedValue(entry,'[side_hoops]['+side+'][positions]['+i+']','');return v===''?null:Number(v);})
            }])):null,
            benchPosition:visualValue('bench_position',entry,'long'),
            benchSides:Object.fromEntries(['long_1','long_2','end_1','end_2'].map(side=>[side,{
                enabled:!!entry.querySelector('input[type=checkbox][name$="[bench_sides]['+side+'][enabled]"]')?.checked,
                count:Number(nestedValue(entry,'[bench_sides]['+side+'][count]',1)),
                type:nestedValue(entry,'[bench_sides]['+side+'][type]','inherit'),
                chair_count:Number(nestedValue(entry,'[bench_sides]['+side+'][chair_count]',3)),
                chair_spacing:Number(nestedValue(entry,'[bench_sides]['+side+'][chair_spacing]',.20))
            }])),
            protectionNets:indoor?Object.fromEntries(['end_1','end_2'].map(side=>[side,!!entry.querySelector('input[type=checkbox][name$="[protection_nets]['+side+']"]')?.checked])):null,
            protectionNetSettings:indoor?Object.fromEntries(['end_1','end_2'].map(side=>{
                const key='[protection_net_settings]['+side+']';
                const height=nestedValue(entry,key+'[height_meters]','');
                return [side,{color:nestedValue(entry,key+'[color]','#50321f'),
                    bottom_meters:Number(nestedValue(entry,key+'[bottom_meters]',2.5)),
                    width_percent:Number(nestedValue(entry,key+'[width_percent]',75)),
                    height_meters:height===''?null:Number(height),
                    position_percent:Number(nestedValue(entry,key+'[position_percent]',50))}];
            })):null,
            windowSides:Object.fromEntries(['long_1','long_2'].map(side=>[side,indoor&&!!entry.querySelector('input[type=checkbox][name$="[window_sides]['+side+']"]')?.checked])),
            windowSill:Number(visualValue('window_sill',entry,0)),windowHeight:Number(visualValue('window_height',entry,1.5)),
            windows:false,wallPads:indoor&&visualFlag('wall_pads',entry),
            net:amenity('hoop-nets',entry),netType:visualValue('net_type',entry,'rope'),fence:amenity('fence',entry),
            lights:amenity('lighting',entry),bench:amenity('benches',entry)||amenity('team-benches',entry)};
    }
    function syncDimensions(entry, changed = false) {
        const picker = entry.querySelector('[data-court-dimensions]');
        const fields = entry.querySelector('[data-court-dimension-fields]');
        if (!picker || !fields) return;
        const l = entry.querySelector('[data-court-length]'), w = entry.querySelector('[data-court-width]');
        entry.querySelector('[data-court-dimension-picker]').hidden = false;
        if (changed) {
            if (picker.value !== 'custom') {
                const [a,b] = picker.value.split('x');
                l.value = a || ''; w.value = b || '';
            }
        }
        fields.hidden = picker.value !== 'custom';
        const needed = picker.value === 'custom';
        l.required = needed; w.required = needed;
        const note=entry.querySelector('[data-size-note]');if(note)note.hidden=picker.value!=='';
        // Inputs remain enabled and part of the one canonical POST.
    }
    function updatePreview() {
        cleanupBannerUrls();
        const entry=active(); if (!entry) return;
        const allRows=rows();
        allRows.forEach(e=>{
            e.classList.toggle('is-preview-active',e===entry);
            const button=e.querySelector('[data-preview-court]');
            if(button){button.hidden=allRows.length===1||e===entry;button.setAttribute('aria-pressed',String(e===entry));}
        });
        zonePicker.closest('[data-preview-picker]').hidden=allRows.length<2;
        zonePicker.replaceChildren(...allRows.map((e,i)=>{
            const option=document.createElement('option');
            option.value=e.dataset.index;
            option.textContent=value(courtField('name',e))||'Игровая зона '+(i+1);
            option.selected=e===entry;
            return option;
        }));
        const cfg=config();
        const geometry=geometrySignature(cfg);
        if (scene && geometry !== lastGeometry) {
            lastGeometry=geometry;
            clearTimeout(timer);
            timer=setTimeout(()=>{timer=undefined;scene?.rebuild();},80);
        } else if(scene && timer===undefined) {
            for(const key of colorKeys)scene.setColor(key,cfg[key]);
        }
    }
    function refreshRows() {
        rows().forEach(e=>{
            syncDimensions(e);
            syncVisual(e);
            if(!e.querySelector('[data-preview-court]')){
                const b=document.createElement('button');b.type='button';b.className='venue-wizard__preview-court';
                b.dataset.previewCourt='';b.textContent='Настроить';e.insertBefore(b,e.querySelector('.venue-wizard__court-layout')||e.querySelector('.venue-court-entry__grid'));
            }
        });
        updatePreview();
    }
    function selectRow(entry) { if(entry&&list.contains(entry)){row=entry;updatePreview();} }
    zonePicker.addEventListener('change',()=>{
        const entry=rows().find(e=>e.dataset.index===zonePicker.value);
        selectRow(entry);
        entry?.scrollIntoView({block:'nearest',behavior:reduced.matches?'auto':'smooth'});
    });
    function revealField(field){
        const entry=field?.closest('[data-court-entry]');
        if(entry)selectRow(entry);
        for(let host=field?.closest('details');host;host=host.parentElement?.closest('details'))host.open=true;
    }

    if(editing){
        root.classList.add('is-enhanced');
        const entry=active();
        const saveVisual=form.querySelector('[name=save_visual_configuration]');
        function update(e){
            if(e?.target?.matches('[data-court-dimensions]'))syncDimensions(entry,true);
            if(e?.target?.name?.includes('[visual_settings]')||e?.target?.matches('[data-logo-file],[data-banner-file],[name$="[ceiling_height_meters]"],[name$="[marking_condition]"]'))saveVisual.checked=true;
            if(e?.target?.name?.endsWith('[surface_type]')){
                const field=visualField('surface_color',entry);
                if(field)field.value=surfaceTints[e.target.value]||'#bdbdbd';
            }
            entry.querySelector('[data-court-caption]').textContent=value(courtField('name',entry));
            syncVisual(entry);updatePreview();
        }
        syncDimensions(entry);update();
        form.addEventListener('change',update);
        form.addEventListener('input',update);
        form.addEventListener('invalid',e=>revealField(e.target),true);
        expandButton.addEventListener('click',()=>{
            expanded=!expanded;sticky.classList.toggle('is-expanded',expanded);
            stage.classList.toggle('is-expanded',expanded);
            expandButton.setAttribute('aria-expanded',String(expanded));
            expandButton.textContent=expanded?'×':'⛶';scene?.request();
        });
        window.addEventListener('keydown',e=>{if(e.key==='Escape'&&expanded)expandButton.click();});
        cameraAngle.addEventListener('input',()=>scene?.setView(Number(cameraAngle.value)));
        cameraAuto.addEventListener('change',()=>scene?.request());
        import('./venue-creator-scene.js').then(({mountCourtScene})=>{
            scene=mountCourtScene(root,config,()=>cameraAuto.checked);
            lastGeometry=geometrySignature(config());scene?.setView(Number(cameraAngle.value));
            if(scene)placeholder.hidden=true;
        }).catch(()=>{root.querySelector('[data-scene-status]').textContent='3D недоступно.';});
        return;
    }
    const format = (label,text) => {const div=document.createElement('div');const dt=document.createElement('dt');dt.textContent=label;const dd=document.createElement('dd');dd.textContent=text||'Не указано';div.append(dt,dd);return div;};
    function review() {
        const host=form.querySelector('[data-wizard-review]'); host.replaceChildren();
        const card=(title,target,fields)=>{
            const box=document.createElement('section');box.className='venue-wizard__review-card';
            const h=document.createElement('h3');h.textContent=title;
            const edit=document.createElement('button');edit.type='button';edit.textContent='Изменить';edit.className='venue-wizard__edit';edit.dataset.wizardGo=String(target);
            const dl=document.createElement('dl');fields.forEach(([label,text])=>dl.append(format(label,text)));
            box.append(h,edit,dl);host.append(box);
        };
        card('Площадка и расположение',1,[['Адрес',value(form.querySelector('[data-address-suggest-input]'))],['Метро',form.querySelector('[data-address-metro-summary]')?.textContent?.trim()]]);
        card('Детали площадки',2,[['Название',value(get('name'))],['Тип',selected(get('type'))],['Условия посещения',selected(get('access_type'))],['Фото',get('photo')?.files?.[0]?.name||restoredPhoto?.name||'Не добавлено'],['Удобства',[...form.querySelectorAll('.venue-court-creator__shared input:checked')].map(e=>e.closest('label').textContent.trim()).join(', ')],['Краткое описание',value(get('short_description'))],['Подробное описание',value(get('full_description'))]]);
        rows().forEach((entry,i)=>{
            const d=dimensions(entry);
            card(value(courtField('name',entry))||'Зал / корт '+(i+1),0,[['Тип',selected(courtField('environment',entry))],['Кольца',selected(courtField('hoops_count',entry))],['Покрытие',selected(courtField('surface_type',entry))],['Размеры',d.valid?d.L+' × '+d.W+' м':'Не указаны'],['Высота зала',courtField('environment',entry)?.value==='indoor'?value(courtField('ceiling_height_meters',entry)):'—'],['Разметка',selected(courtField('marking_condition',entry))],['Крепление',selected(visualField('mount',entry))],['Щит',selected(visualField('board',entry))],['Баннер',selected(entry.querySelector('[data-banner-mode]'))],['Оснащение',[...entry.querySelectorAll('[data-amenity-alias] input:checked')].map(e=>e.closest('label').textContent.trim()).join(', ')]]);
        });
    }
    function show(n, move=false) {
        step=Math.max(0,Math.min(3,n));furthest=Math.max(furthest,step);
        root.dataset.wizardStep=String(step);
        if(step!==0&&expanded)setExpanded(false);
        sticky.hidden=step!==0;

        panels.forEach((p,i)=>{p.hidden=i!==step;});
        tabs.forEach((b,i)=>{b.disabled=i>furthest;if(i===step)b.setAttribute('aria-current','step');else b.removeAttribute('aria-current');});
        back.hidden=step===0;next.hidden=step===3;submit.hidden=step!==3;count.textContent='Шаг '+(step+1)+' из 4';
        if(step===3)review();
        if(move){
            tabs[step]?.focus({preventScroll:true});
            goWizard();
            form.querySelector('.venue-r5-body').scrollTop=0;
        }
        scheduleLayout();
    }
    function fieldPanel(field){return Number(field?.closest('[data-wizard-step]')?.dataset.wizardStep ?? -1);}
    function ensureAddress() {
        const a=form.querySelector('[data-address-suggest-input]');
        if(a)a.setCustomValidity(form.querySelector('[data-address-selected]')?.value==='1'?'':'Выберите точный адрес из подсказок или воспользуйтесь геолокацией.');
    }
    function validate(n){
        if(n===1)ensureAddress();
        const fields=[...panels[n].querySelectorAll('input,select,textarea')].filter(e=>e.willValidate);
        const invalid=fields.find(e=>!e.validity.valid);
        if(!invalid)return true;
        show(n);
        if(invalid.matches('[data-court-length],[data-court-width]')){
            const entry=invalid.closest('[data-court-entry]');entry.querySelector('[data-court-dimensions]').value='custom';syncDimensions(entry);
        }
        revealField(invalid);
        invalid.reportValidity();
        invalid.focus({preventScroll:true});invalid.scrollIntoView({block:'nearest',behavior:reduced.matches?'auto':'smooth'});
        return false;
    }
    function advance(){if(validate(step)&&step<3)show(step+1,true);}
    nav.hidden=false;count.hidden=false;
    form.addEventListener('click',e=>{
        const button=e.target.closest('button');
        if(!button)return;
        if(button===next){advance();return;}
        if(button===back){show(step-1,true);return;}
        if(button.hasAttribute('data-wizard-go')){
            const n=Number(button.dataset.wizardGo);
            if(n<=furthest&&(n<=step||validate(step)))show(n,true);
            return;
        }
        if(button.hasAttribute('data-preview-court'))selectRow(button.closest('[data-court-entry]'));
        if(button.hasAttribute('data-court-add')||button.hasAttribute('data-court-remove'))queueMicrotask(()=>{
            if(button.hasAttribute('data-court-add'))row=rows().at(-1);
            refreshRows();
            if(button.hasAttribute('data-court-add'))active()?.scrollIntoView({block:'nearest',behavior:'smooth'});
        });
    });
    form.addEventListener('focusin',e=>{if(e.target.closest('.venue-r5-fields'))selectRow(e.target.closest('[data-court-entry]'));});
    form.addEventListener('change',e=>{
        if(e.target.name?.endsWith('[visual_settings][seat_type]')){
            const entry=e.target.closest('[data-court-entry]');
            const chair=e.target.value==='chair';
            const seat=visualField('seat_color',entry),frame=visualField('seat_frame_color',entry);
            if(seat&&['#171717','#9f7753'].includes(seat.value))seat.value=chair?'#171717':'#9f7753';
            if(frame&&['#171717','#b9c0c5'].includes(frame.value))frame.value=chair?'#171717':'#b9c0c5';
        }
        const entry=e.target.closest('[data-court-entry]');
        if(entry){
            row=entry;
            if(e.target.matches('[data-court-dimensions]'))syncDimensions(entry,true);
            if(e.target.name.endsWith('[surface_type]')){
                const field=visualField('surface_color',entry);
                if(field)field.value=surfaceTints[e.target.value]||'#bdbdbd';
            }
            syncVisual(entry);updatePreview();
        }
    });
    form.addEventListener('input',e=>{const entry=e.target.closest('[data-court-entry]');if(entry){row=entry;syncVisual(entry);updatePreview();}});
    form.addEventListener('invalid',e=>{const n=fieldPanel(e.target);if(n>=0&&n!==step)show(n);revealField(e.target);},true);
    form.addEventListener('venue-create:server-errors',e=>{
        const keys=Object.keys(e.detail?.errors||{});
        const key=keys[0]||'';
        const n=key.startsWith('initial_courts')?0:key.startsWith('location')?1:2;
        show(n);
        if(n===0){
            const field=[...form.elements].find(e=>e.type!=='hidden'&&e.name===key.replace(/\.([^.]*)/g,'[$1]'));
            revealField(field);
        }
        if(n===0 && /^initial_courts\.\d+\.(?:length|width)_meters$/.test(key)){
            const field=[...form.elements].find(e=>e.name===key.replace(/\.([^.]*)/g,'[$1]'));
            const entry=field?.closest('[data-court-entry]');
            if(entry){entry.querySelector('[data-court-dimensions]').value='custom';syncDimensions(entry);}
        }
    });
    // The guest continuation is explicit. No network write until auth and a
    // fresh confirmation; use the existing shared submit handler afterwards.
    async function requestAuthentication() {
        if(savingDraft) return;
        savingDraft=true;submit.disabled=true;
        status.textContent='Сохраняем заполненные данные перед входом…';
        try {
            await saveVenueDraft(new FormData(form), returnPath);
            status.textContent='После входа вернёмся к проверке площадки.';
            authTrigger.click();
        } catch {
            status.textContent='Не удалось сохранить данные перед входом. Не закрывайте страницу; проверьте доступность хранилища браузера и размер фото (до 10 МБ).';
        } finally { savingDraft=false;submit.disabled=false; }
    }

    const photoInput=get('photo');
    let photoNote;
    function showRestoredPhoto() {
        photoNote?.remove();
        if(!restoredPhoto) return;
        photoNote=document.createElement('span');
        photoNote.className='venue-wizard__restored-photo';
        const label=document.createElement('span');
        label.textContent='Сохранено фото: '+restoredPhoto.name+' ';
        const remove=document.createElement('button');
        remove.type='button';remove.className='venue-wizard__edit';remove.textContent='Убрать';
        remove.addEventListener('click',()=>{restoredPhoto=null;photoNote.remove();});
        photoNote.append(label,remove);photoInput.after(photoNote);
    }
    photoInput?.addEventListener('change',()=>{restoredPhoto=null;photoNote?.remove();});
    form.addEventListener('formdata',e=>{
        if(restoredPhoto&&!photoInput?.files?.length) e.formData.set('photo',restoredPhoto,restoredPhoto.name);
        // AuthDialog can regenerate the session token during inline login.
        const csrf=document.querySelector('meta[name="csrf-token"]')?.content;
        if(csrf) e.formData.set('_token',csrf);
    });
    form.addEventListener('venue-create:saved',clearVenueDraft);

    async function restoreDraft() {
        if(studio||!hasVenueDraft()) return;
        form.inert=true;
        try {
            const draft=await loadVenueDraft(returnPath);
            if(!draft) return;
            const indices=draftCourtIndices(draft.fields);
            if(!indices.length||indices.length>10) throw new Error('Invalid court count');
            while(rows().length>indices.length) rows().at(-1).querySelector('[data-court-remove]').click();
            while(rows().length<indices.length) {
                const before=rows().length;
                form.querySelector('[data-court-add]').click();
                if(rows().length===before) throw new Error('Cannot restore courts');
            }
            const values=remapVenueFields(draft.fields,rows().map(e=>e.dataset.index));
            for(const field of form.elements) {
                if(!field.name||['_token','photo'].includes(field.name)||field.type==='file') continue;
                if(field.type==='hidden'&&field.name.includes('[visual_settings]'))continue;
                const entries=values.get(field.name)||[];
                if(field.type==='checkbox'||field.type==='radio') field.checked=entries.includes(field.value);
                else if(field.multiple&&field.options) for(const option of field.options) option.selected=entries.includes(option.value);
                else if(entries.length) field.value=entries[0];
            }
            // Recompute conditional amenities only after all row fields are restored.
            for(const entry of rows()) {
                const prefix='initial_courts['+entry.dataset.index+'][visual_settings]';
                const marking=courtField('marking_condition',entry)?.value||'good';
                if(!values.has(prefix+'[center_circle]')){
                    const old=values.get(prefix+'[center_fill]');
                    const field=visualField('center_circle',entry);
                    if(field)field.value=marking==='good'?(old?.includes('1')?'filled':'outline'):'none';
                }
                for(const [key,enabled] of [['three_point',marking==='good'],['key_marking',marking!=='none']]){
                    if(!values.has(prefix+'['+key+']')){
                        const field=visualField(key,entry);if(field)field.checked=enabled;
                    }
                }
                courtField('environment',entry)?.dispatchEvent(new Event('change',{bubbles:true}));
                const picker=entry.querySelector('[data-court-dimensions]');
                if(picker){
                    const d=dimensions(entry);
                    const preset=d.valid?d.L+'x'+d.W:'';
                    picker.value=d.known?([...picker.options].some(o=>o.value===preset)?preset:'custom'):'';
                }
            }
            for(const [name,file] of draft.bannerFiles||[]){
                const oldIndex=/^initial_courts\[(\d+)\]/.exec(name)?.[1];
                const liveIndex=rows()[indices.indexOf(oldIndex)]?.dataset.index;
                if(liveIndex===undefined)continue;
                const input=get('initial_courts['+liveIndex+']['+ (name.endsWith('[center_logo_image]')?'center_logo_image':'banner_image') +']');
                if(input&&file instanceof File){
                    const transfer=new DataTransfer();
                    transfer.items.add(file);input.files=transfer.files;
                }
            }
            restoredPhoto=draft.photo||null;
            showRestoredPhoto();
            get('name')?.dispatchEvent(new Event('input',{bubbles:true}));
            const address=form.querySelector('[data-address-suggest-input]');
            address?.dispatchEvent(new Event('address-suggest:sync'));
            address?.dispatchEvent(new Event('address-suggest:restored'));
            ensureAddress();
            refreshRows();furthest=3;show(3,true);
            status.textContent='Данные восстановлены. Проверьте их и подтвердите добавление площадки.';
        } catch {
            status.textContent='Не удалось восстановить сохранённые данные. Черновик можно повторно открыть в этой вкладке.';
        } finally { form.inert=false; }
    }

    form.addEventListener('submit',e=>{
        if(step!==3){e.preventDefault();e.stopImmediatePropagation();advance();return;}
        for(let i=0;i<3;i++){if(!validate(i)){e.preventDefault();e.stopImmediatePropagation();return;}}
        if(studio){e.preventDefault();e.stopImmediatePropagation();status.textContent='Демонстрация: данные не отправлены.';return;}
        if(authTrigger&&!authenticated()){
            e.preventDefault();e.stopImmediatePropagation();void requestAuthentication();
        }
    },true);
    form.addEventListener('keydown',e=>{
        if(e.key==='Enter'&&e.target.matches('input:not([type=file]):not([data-address-suggest-input])')&&step!==3){e.preventDefault();advance();}
    });
    // Preserve native no-JS form; enhance only this page, not the shared wallet dialog.
    // Avoid a hidden invalid field being focused before its step can be revealed.
    form.noValidate=true;
    root.classList.add('is-enhanced');
    const visibleHeader=()=>studio ? (document.querySelector('[data-studio-header]')?.offsetHeight||0) : (parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--app-sticky-offset'))||0);
    function goWizard(){
        // At the dock the primary header has scrolled away; target the remaining context bar.
        const dockHeader=studio?visibleHeader():(document.querySelector('[data-app-context-bar]')?.offsetHeight||0);
        const top=form.getBoundingClientRect().top+scrollY-dockHeader;
        window.scrollTo({top:Math.max(0,top),behavior:reduced.matches?'instant':'smooth'});
    }
    root.querySelector('[data-hero-cta]').addEventListener('click',goWizard);
    function setExpanded(value){
        expanded=value;
        sticky.classList.toggle('is-expanded',expanded);
        expandButton.setAttribute('aria-expanded',String(expanded));
        expandButton.setAttribute('aria-label',expanded?'Закрыть полноэкранный просмотр':'На весь экран');
        expandButton.textContent=expanded?'×':'⛶';
        scheduleLayout();
    }
    expandButton.addEventListener('click',()=>setExpanded(!expanded));
    window.addEventListener('keydown',e=>{if(e.key==='Escape'&&expanded){setExpanded(false);expandButton.focus();}});
    cameraAngle.addEventListener('input',()=>{manualCamera=true;scene?.setView(Number(cameraAngle.value));});
    cameraAuto.addEventListener('change',()=>scene?.request());
    function layout(){
        scrollFrame=0;
        const offset=visibleHeader(), narrow=matchMedia('(max-width:1049px)').matches;
        const editable=document.activeElement?.matches('input:not([type=checkbox]):not([type=radio]):not([type=range]),textarea,[contenteditable=true]');
        const keyboard=narrow&&editable&&window.visualViewport&&window.visualViewport.height<innerHeight*.75;
        root.classList.toggle('is-scene-unpinned',Boolean(keyboard));
        root.style.setProperty('--vc-dock-top',offset+'px');
        root.style.setProperty('--vc-tabs-height',nav.offsetHeight+'px');
        root.style.setProperty('--vc-dock-height',narrow&&!keyboard&&step===0?(sticky.offsetHeight+12)+'px':'0px');
        if(step!==0){stage.hidden=true;pinned=false;return;}
        stage.hidden=false;
        const heroRect=hero.getBoundingClientRect(), a=heroAnchor.getBoundingClientRect(), b=previewAnchor.getBoundingClientRect();
        const {progress:p,rect}=resolveVenueR5Dock({header:offset,heroTop:heroRect.top,heroHeight:heroRect.height,
            tabsTop:nav.getBoundingClientRect().top,heroAnchor:a,previewAnchor:b,expanded,reducedMotion:reduced.matches});
        for(const k of ['left','top','width','height'])stage.style[k]=rect[k]+'px';
        pinned=p>=.995&&!keyboard;
        stage.classList.toggle('is-moving',!expanded&&p>.005&&p<.995);
        stage.classList.toggle('is-expanded',expanded);
        stage.classList.toggle('is-docked',pinned||expanded);
        if(bonus)bonus.style.opacity=String(expanded?0:Math.max(0,1-p*2.7));
        placeholder.style.opacity=String(.23*(1-Math.max(0,Math.min(1,(p-.45)/.45))));
        viewProgress=manualCamera&&p>=.995?Number(cameraAngle.value):p;
        if(!manualCamera)cameraAngle.value=String(p);
        scene?.setView(viewProgress);
    }
    function scheduleLayout(){if(!scrollFrame)scrollFrame=requestAnimationFrame(layout);}
    window.addEventListener('scroll',scheduleLayout,{passive:true});
    window.addEventListener('resize',scheduleLayout,{passive:true});
    window.addEventListener('mskba:header-visibility',scheduleLayout);
    window.visualViewport?.addEventListener('resize',scheduleLayout,{passive:true});
    const ro=new ResizeObserver(scheduleLayout);ro.observe(hero);ro.observe(nav);ro.observe(sticky);
    refreshRows();show(0);layout();
    submit.disabled=false;
    if(document.readyState==='loading') document.addEventListener('DOMContentLoaded',()=>void restoreDraft(),{once:true});
    else void restoreDraft();
    import('./venue-creator-scene.js').then(({mountCourtScene})=>{
        scene=mountCourtScene(root,config,()=>pinned&&cameraAuto.checked);
        lastGeometry=geometrySignature(config());scene?.setView(viewProgress);
    }).catch(()=>{root.querySelector('[data-scene-status]').textContent='3D недоступно; показана схема площадки.';});
    if(studio){
        const address=form.querySelector('[data-address-suggest-input]');
        const fake=()=>{
            address.value='Москва, Тестовая улица, 1';
            form.querySelector('[data-address-selected]').value='1';
            form.querySelector('[data-address-metro-summary]').textContent='Сокол (пример)';
            ensureAddress();
        };
        form.querySelector('[data-address-current-location]')?.addEventListener('click',fake);
        form.querySelector('[data-venue-address-manual]')?.addEventListener('click',()=>address.focus());
        address?.addEventListener('change',()=>{if(address.value.trim())fake();});
    }
}
document.querySelectorAll('[data-venue-landing]').forEach(mountVenueCreator);
