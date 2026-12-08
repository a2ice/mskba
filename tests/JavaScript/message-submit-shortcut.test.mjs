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

test('rental composer keeps hint outside the composer and attachment directly before actions',()=>{
    const read=path=>readFileSync(new URL('../../'+path,import.meta.url),'utf8');
    const template=read('resources/themes/mskba_app/views/pages/account/booking-request-conversation.blade.php');
    const composer=template.slice(template.indexOf('data-rental-chat-compose'),template.indexOf('data-rental-review-dialog'));
    assert.match(composer,/<\/form>\s*@include\('components.message-submit-hint'\)/);
    assert.doesNotMatch(composer.slice(0,composer.indexOf('</form>')), /components.message-submit-hint/);
    assert.ok(composer.indexOf('data-rental-file-name') < composer.indexOf('app-messages__rental-attach'));
    assert.ok(composer.indexOf('app-messages__rental-attach') < composer.indexOf('app-messages__rental-actions'));
    const css=read('resources/themes/mskba_app/css/booking-request-chat.css');
    assert.match(css,/\.app-messages__rental-file-name:empty\{display:none\}/);
    assert.match(css,/\[data-rental-chat-root\] \.app-messages__compose-footer\{gap:12px\}/);
    const shared=read('resources/themes/mskba_app/css/account-messages.css');
    assert.match(shared,/\.app-messages__compose \+ \.mskba-message-submit-hint\{flex:none;margin-top:-6px;padding-inline:18px\}/);
    assert.match(shared,/\.app-messages__compose \+ \.mskba-message-submit-hint\{padding-inline:14px\}/);
    assert.match(shared,/padding:16px var\(--message-text-inset\) 12px/);
    assert.match(shared,/--message-text-inset:14px/);
});

test('all account conversation hints follow their composer form',()=>{
    for(const name of ['booking-request','direct','game-invitation','operator','profile-request','support-ticket','team-request']){
        const html=readFileSync(new URL('../../resources/themes/mskba_app/views/pages/account/'+name+'-conversation.blade.php',import.meta.url),'utf8');
        assert.match(html,/<\/form>\s*@include\('components.message-submit-hint'\)/,name);
    }
});
