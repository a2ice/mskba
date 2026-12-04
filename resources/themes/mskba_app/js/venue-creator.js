import '../css/venue-creator.css';
import { resolveVenueDock } from './venue-creator-scroll.js';
import { saveVenueDraft, loadVenueDraft, clearVenueDraft, hasVenueDraft, draftCourtIndices, remapVenueFields } from './venue-creator-draft.js';

function mountVenueCreator(root) {
    const form = root.querySelector('[data-venue-wizard]');
    if (!form) return;
    const studio = form.hasAttribute('data-venue-studio');
    const panels = [...form.querySelectorAll('[data-wizard-step]')];
    const nav = form.querySelector('[data-wizard-nav]');
    const tabs = [...nav.querySelectorAll('[data-wizard-go]')];
    const back = form.querySelector('[data-wizard-back]');
    const next = form.querySelector('[data-wizard-next]');
    const submit = form.querySelector('[data-venue-submit]');
    const count = form.querySelector('[data-wizard-count]');
    const status = form.querySelector('[data-venue-create-status]');
    const sticky = root.querySelector('[data-scene-sticky]');
    const hero = root.querySelector('.venue-landing__hero');
    const list = form.querySelector('[data-court-list]');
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
        let L=d.valid?d.L:half?11:28, W=d.valid?d.W:15;
        // Limit geometry complexity without changing submitted dimensions.
        const factor = Math.min(1,60/Math.max(L,W));
        L=Math.max(1,L*factor); W=Math.max(1,W*factor);
        return {half,L,W,known:d.known,valid:true,indoor:courtField('environment',entry)?.value==='indoor',
            surface:courtField('surface_type',entry)?.value||'rubber',
            net:amenity('hoop-nets',entry),fence:amenity('fence',entry),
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
        // Inputs remain enabled and part of the one canonical POST.
    }
    function updatePreview() {
        const entry=active(); if (!entry) return;
        rows().forEach(e=>{
            e.classList.toggle('is-preview-active',e===entry);
            const button=e.querySelector('[data-preview-court]');
            if(button){button.hidden=rows().length===1;button.setAttribute('aria-pressed',String(e===entry));}
        });
        const geometry=JSON.stringify(config());
        if (scene && geometry !== lastGeometry) {
            lastGeometry=geometry;
            clearTimeout(timer);
            timer=setTimeout(()=>scene?.rebuild(),100);
        }
    }
    function refreshRows() {
        rows().forEach(e=>{
            syncDimensions(e);
            if(!e.querySelector('[data-preview-court]')){
                const b=document.createElement('button');b.type='button';b.className='venue-wizard__preview-court';
                b.dataset.previewCourt='';b.textContent='Предпросмотр';e.insertBefore(b,e.querySelector('.venue-wizard__court-layout')||e.querySelector('.venue-court-entry__grid'));
            }
        });
        updatePreview();
    }
    function selectRow(entry) { if(entry&&list.contains(entry)){row=entry;updatePreview();} }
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
            card(value(courtField('name',entry))||'Зал / корт '+(i+1),0,[['Тип',selected(courtField('environment',entry))],['Кольца',selected(courtField('hoops_count',entry))],['Покрытие',selected(courtField('surface_type',entry))],['Размеры',d.valid?d.L+' × '+d.W+' м':'Не указаны'],['Оснащение',[...entry.querySelectorAll('.venue-court-entry__equipment input:checked')].map(e=>e.closest('label').textContent.trim()).join(', ')]]);
        });
    }
    function show(n, move=false) {
        step=Math.max(0,Math.min(3,n));furthest=Math.max(furthest,step);
        panels.forEach((p,i)=>{p.hidden=i!==step;});
        tabs.forEach((b,i)=>{b.disabled=i>furthest;if(i===step)b.setAttribute('aria-current','step');else b.removeAttribute('aria-current');});
        back.hidden=step===0;next.hidden=step===3;submit.hidden=step!==3;count.textContent='Шаг '+(step+1)+' из 4';
        if(step===3)review();
        if(move){
            tabs[step]?.focus({preventScroll:true});
            const panelRect=panels[step].getBoundingClientRect();
            const top=Math.max(sticky.getBoundingClientRect().bottom,nav.getBoundingClientRect().bottom)+18;
            if(panelRect.top<top||panelRect.top>innerHeight*.65){
                panels[step].scrollIntoView({block:'start',behavior:reduced.matches?'auto':'smooth'});
            }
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
        invalid.reportValidity();
        invalid.focus({preventScroll:true});invalid.scrollIntoView({block:'start',behavior:reduced.matches?'auto':'smooth'});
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
        if(button.hasAttribute('data-court-add')||button.hasAttribute('data-court-remove'))queueMicrotask(refreshRows);
    });
    form.addEventListener('focusin',e=>selectRow(e.target.closest('[data-court-entry]')));
    form.addEventListener('change',e=>{
        const entry=e.target.closest('[data-court-entry]');
        if(entry){row=entry;if(e.target.matches('[data-court-dimensions]'))syncDimensions(entry,true);updatePreview();}
    });
    form.addEventListener('input',e=>{const entry=e.target.closest('[data-court-entry]');if(entry){row=entry;updatePreview();}});
    form.addEventListener('invalid',e=>{const n=fieldPanel(e.target);if(n>=0&&n!==step)show(n);},true);
    form.addEventListener('venue-create:server-errors',e=>{
        const keys=Object.keys(e.detail?.errors||{});
        const key=keys[0]||'';
        const n=key.startsWith('initial_courts')?0:key.startsWith('location')?1:2;
        show(n);
        if(n===0 && /(?:length|width)_meters$/.test(key)){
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
                if(!field.name||['_token','photo'].includes(field.name)) continue;
                const entries=values.get(field.name)||[];
                if(field.type==='checkbox'||field.type==='radio') field.checked=entries.includes(field.value);
                else if(field.multiple&&field.options) for(const option of field.options) option.selected=entries.includes(option.value);
                else if(entries.length) field.value=entries[0];
            }
            // Recompute conditional amenities only after all row fields are restored.
            for(const entry of rows()) {
                courtField('environment',entry)?.dispatchEvent(new Event('change',{bubbles:true}));
                const picker=entry.querySelector('[data-court-dimensions]');
                if(picker){
                    const d=dimensions(entry);
                    const preset=d.valid?d.L+'x'+d.W:'';
                    picker.value=d.known?([...picker.options].some(o=>o.value===preset)?preset:'custom'):'';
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
    function layout(){
        scrollFrame=0;
        const visibleHeader=studio ? (document.querySelector('[data-studio-header]')?.offsetHeight||0) : (parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--app-sticky-offset'))||0);
        const heroRect=hero.getBoundingClientRect(), narrow=matchMedia('(max-width:699px)').matches;
        const slot=root.querySelector('[data-mobile-scene-slot]');
        const anchor=narrow&&slot ? slot.getBoundingClientRect() : null;
        const rootRect=root.getBoundingClientRect();
        const summaryHeight=0;
        const startHeight=anchor ? Math.max(1,anchor.height) : Math.min(400,Math.max(270,heroRect.height));
        const dockHeight=anchor ? Math.round(Math.max(100,Math.min(144,startHeight*.62))) : Math.round(Math.min(170,startHeight*.48,innerHeight*.23));
        const offset=visibleHeader;
        const dockPadding=12;
        const editable=document.activeElement?.matches('input:not([type=checkbox]):not([type=radio]),textarea,[contenteditable=true]');
        const keyboard=narrow&&editable&&window.visualViewport&&window.visualViewport.height<innerHeight*.75;
        const initialTop=anchor?anchor.top-heroRect.top:Math.max(0,(heroRect.height-startHeight)/2);
        // Finish the camera transition as the bottom of the hero reaches the dock.
        const endBottom=heroRect.height;
        const {progress,p,trackTop,modelHeight,paddingTop,groupHeight}=resolveVenueDock({
            heroTop:heroRect.top,initialTop,initialHeight:startHeight,dockHeight,summaryHeight,endBottom,offset,dockPadding,reducedMotion:reduced.matches
        });
        const widthStart=narrow?100:60, widthEnd=narrow?100:51;
        const width=widthStart+(widthEnd-widthStart)*p;
        const leftStart=narrow?0:40, leftEnd=(100-widthEnd)/2;
        const left=leftStart+(leftEnd-leftStart)*p;
        pinned=progress>=1&&!keyboard;
        viewProgress=p;
        root.style.setProperty('--vc-track-top',(heroRect.top-rootRect.top+trackTop)+'px');
        root.style.setProperty('--vc-height',modelHeight+'px');
        root.style.setProperty('--vc-model-height',modelHeight+'px');
        root.style.setProperty('--vc-group-height',groupHeight+'px');
        root.style.setProperty('--vc-padding-top',paddingTop+'px');
        root.style.setProperty('--vc-tabs-height',nav.offsetHeight+'px');
        root.style.setProperty('--vc-width',width+'%');
        root.style.setProperty('--vc-left',left+'%');
        root.style.setProperty('--vc-dock-height',keyboard?'0px':(dockHeight+summaryHeight+dockPadding)+'px');
        root.style.setProperty('--vc-glow',String(p));
        root.style.setProperty('--vc-dock-top',offset+'px');
        root.classList.toggle('is-scene-docked',pinned);
        root.classList.toggle('is-scene-unpinned',Boolean(keyboard));
        scene?.setView(viewProgress);
    }
    function scheduleLayout(){if(!scrollFrame)scrollFrame=requestAnimationFrame(layout);}
    window.addEventListener('scroll',scheduleLayout,{passive:true});
    window.addEventListener('resize',scheduleLayout,{passive:true});
    window.addEventListener('mskba:header-visibility',scheduleLayout);
    window.visualViewport?.addEventListener('resize',scheduleLayout,{passive:true});
    const ro=new ResizeObserver(scheduleLayout);ro.observe(hero);ro.observe(nav);
    refreshRows();show(0);layout();
    submit.disabled=false;
    if(document.readyState==='loading') document.addEventListener('DOMContentLoaded',()=>void restoreDraft(),{once:true});
    else void restoreDraft();
    import('./venue-creator-scene.js').then(({mountCourtScene})=>{
        scene=mountCourtScene(root,config,()=>pinned);
        lastGeometry=JSON.stringify(config());scene?.setView(viewProgress);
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
