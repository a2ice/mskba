import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {handleMessageSubmitShortcut} from '../../resources/js/message-submit-shortcut.js';
function fixture(overrides={}){
    let sent=0,prevented=0;
    const form={dataset:{chatCanPost:'true'},getAttribute:()=>null,requestSubmit(button){assert.equal(button,send);sent++;}};
    const send={type:'submit',form,disabled:false};
    form.elements=[{type:'submit',form:{},hidden:false},send];
    const field={matches:()=>true,form,value:'Привет'};
    const event={key:'Enter',ctrlKey:true,target:field,preventDefault(){prevented++;},...overrides};
    return {event,field,form,send,result:()=>[sent,prevented]};
}
test('Ctrl and Cmd Enter submit exactly once via the actual form submitter',()=>{
    for(const keys of [{ctrlKey:true},{ctrlKey:false,metaKey:true}]){
        const f=fixture(keys);handleMessageSubmitShortcut(f.event);assert.deepEqual(f.result(),[1,1]);
    }
});
test('normal Enter, IME, repeat, empty, read-only and busy forms do not submit',()=>{
    for(const keys of [{ctrlKey:false},{isComposing:true},{repeat:true},{shiftKey:true},{defaultPrevented:true}]){
        const f=fixture(keys);handleMessageSubmitShortcut(f.event);assert.deepEqual(f.result(),[0,0]);
    }
    for(const disable of [f=>f.field.value=' ',f=>f.field.disabled=true,f=>f.field.hidden=true,f=>f.send.disabled=true,f=>f.form.dataset.chatCanPost='false',f=>f.field.matches=()=>false]){
        const f=fixture();disable(f);handleMessageSubmitShortcut(f.event);assert.deepEqual(f.result(),[0,0]);
    }
});


