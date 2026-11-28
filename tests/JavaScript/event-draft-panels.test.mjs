import test from 'node:test';
import assert from 'node:assert/strict';
import {mountEventDraftPanels} from '../../resources/js/event-draft-panels.js';

function fixture(){
    const nodes=new Map();
    const previous={document:globalThis.document,window:globalThis.window,requestAnimationFrame:globalThis.requestAnimationFrame};
    globalThis.document={createElement(){const node={remove(){nodes.delete(node.id)}};return node;},getElementById:id=>nodes.get(id)};
    globalThis.window={matchMedia:()=>({matches:true})};
    globalThis.requestAnimationFrame=fn=>fn();
    function node(){return {hidden:false,disabled:false,dataset:{},listeners:{},attributes:{},
        addEventListener(type,fn){this.listeners[type]=fn;},setAttribute(name,value){this.attributes[name]=value;},
        getAttribute(name){return this.attributes[name]??null;},removeAttribute(name){delete this.attributes[name];},
        scrollIntoView(){this.scrolled=true;},focus(){this.focused=true;}};}
    function makePanel(key,open){
        const panel={...node(),dataset:{draftPanel:key},open};
        const field={...node(),name:key,value:'valid',checkValidity(){return this.value!=='invalid';},
            validationMessage:'Проверьте поле',matches(){return true;},closest(selector){return selector==='[hidden]'?null:{append(error){nodes.set(error.id,error);}};}};
        const saved={...node(),hidden:true},error={...node(),hidden:true},summary=node(),apply=node(),requestError=node(),body=node();
        const map={'[data-draft-saved]':saved,'[data-draft-panel-error]':error,'[data-draft-summary]':summary,'[data-draft-apply]':apply,
            '[data-draft-request-error]':requestError,'.event-draft-panel__body':body};
        panel.querySelector=selector=>selector==='[data-draft-error-id]'?(field.dataset.draftErrorId?field:null):map[selector]??null;
        panel.querySelectorAll=()=>[field];
        return {panel,field,saved,error,summary,apply};
    }
    const parts=[makePanel('base',true),makePanel('schedule',false),makePanel('settings',false)];
    const publish=node(),globalError=node(),footer={...node(),querySelector:selector=>selector==='[data-draft-publish]'?publish:globalError};
    const root={...node(),querySelector:selector=>selector==='[data-draft-footer]'?footer:null,
        querySelectorAll:selector=>selector==='[data-draft-panel]'?parts.map(p=>p.panel):[...parts.map(p=>p.apply),publish]};
    const calls=[];
    mountEventDraftPanels(root,{saveSection:async p=>{calls.push(p.dataset.draftPanel);return {summary:'Saved'};},publish:async()=>{calls.push('publish');return {};}});
    return {parts,publish,calls,restore(){Object.assign(globalThis,previous);}};
}
test('applying closes only current, opens next and removes saved state on change',async()=>{
    const f=fixture();
    try{
        const [first,second,third]=f.parts;
        third.panel.open=true;
        await first.apply.listeners.click();
        assert.equal(first.panel.open,false);
        assert.equal(second.panel.open,true);
        assert.equal(third.panel.open,true);
        assert.equal(first.saved.hidden,false);
        assert.equal(first.summary.textContent,'Saved');
        first.panel.open=true;
        first.field.value='changed';
        first.panel.listeners.input({target:first.field});
        assert.equal(first.saved.hidden,true);
        assert.equal(second.panel.open,true);
        assert.deepEqual(f.calls,['base']);
    }finally{f.restore();}
});
test('publish remains available, opens first invalid collapsed section and validates again',async()=>{
    const f=fixture();
    try{
        const [,second,third]=f.parts;
        second.field.value='invalid';third.field.value='invalid';
        await f.publish.listeners.click();
        assert.deepEqual(f.calls,[]);
        assert.equal(second.panel.open,true);
        assert.equal(second.field.focused,true);
        assert.equal(second.field.attributes['aria-invalid'],'true');
        assert.equal(third.error.hidden,false);
        assert.equal(f.publish.disabled,false);
        second.field.value='valid';second.panel.listeners.input({target:second.field});
        third.field.value='valid';third.panel.listeners.input({target:third.field});
        await f.publish.listeners.click();
        assert.deepEqual(f.calls,['publish']);
    }finally{f.restore();}
});
