import test from 'node:test';
import assert from 'node:assert/strict';
import {createKeyboardTracker, isKeyboardEditable, syncKeyboardHiddenActions} from '../../resources/themes/mskba_app/js/mobile-keyboard.js';

const viewport = {mobile:true, layoutWidth:390, layoutHeight:740, visualHeight:740, visualTop:0, scale:1, editable:false};
const run = () => {
    const track = createKeyboardTracker();
    return changes => track({...viewport,...changes});
};
test('focus and browser chrome alone do not hide navigation', () => {
    const track = run();
    assert.equal(track({}).open,false);
    assert.equal(track({editable:true}).open,false);
    assert.equal(track({editable:true,visualHeight:675}).open,false);
    assert.equal(track({editable:true,visualHeight:370,scale:2}).open,false);
});
test('Safari keyboard hides navigation across scroll and focus changes, restores on close even while focused', () => {
    const track = run();
    track({});
    assert.deepEqual(track({editable:true,visualHeight:420,visualTop:30}),{open:true,offset:290});
    assert.equal(track({editable:false,visualHeight:420}).open,true);
    assert.equal(track({editable:true,visualHeight:420,visualTop:100}).open,true);
    assert.deepEqual(track({editable:true,visualHeight:740}),{open:false,offset:0});
});
test('resizing both Android viewports still hides navigation without adding a second keyboard inset', () => {
    const track = run();
    track({});
    assert.deepEqual(track({editable:true,layoutHeight:420,visualHeight:420}),{open:true,offset:0});
    assert.equal(track({editable:true}).open,false);
    assert.equal(track({mobile:false}).open,false);
});
test('orientation and lack of VisualViewport reset stale keyboard state', () => {
    const track = run();
    track({});
    track({editable:true,visualHeight:420});
    assert.equal(track({layoutWidth:740,layoutHeight:390,visualHeight:390}).open,false);
    assert.equal(track({visualHeight:undefined}).open,false);
});
test('native pickers, readonly and hardware focus are not software keyboard signals', () => {
    for (const type of ['date','time','checkbox','radio','range','file','button']) {
        assert.equal(isKeyboardEditable({tagName:'INPUT',type}),false);
    }
    assert.equal(isKeyboardEditable({tagName:'INPUT',type:'text',readOnly:true}),false);
    assert.equal(isKeyboardEditable({tagName:'INPUT',type:'search'}),true);
    assert.equal(isKeyboardEditable({tagName:'TEXTAREA'}),true);
    assert.equal(isKeyboardEditable({isContentEditable:true}),true);
    assert.equal(isKeyboardEditable({tagName:'INPUT',type:'text',getAttribute:()=> 'none'}),false);
});


test('keyboard dismissal restores dock even if Safari browser chrome returns', () => {
    const track = run();
    track({visualHeight:700});
    assert.equal(track({editable:true,visualHeight:400}).open,true);
    assert.deepEqual(track({editable:true,visualHeight:620}),{open:false,offset:0});
    assert.equal(track({editable:true,visualHeight:620}).open,false);
});

test('keyboard makes only registered sticky actions inert and restores them without disabling controls', () => {
    const control = {disabled: true, value: 'draft'};
    const footer = {inert:false, control};
    const privacy = {inert:false};
    const localApply = {inert:false};
    const doc = {querySelectorAll: selector => {
        assert.equal(selector, '[data-app-keyboard-hide]');
        return [footer, privacy];
    }};
    syncKeyboardHiddenActions(doc,true);
    assert.equal(footer.inert,true);
    assert.equal(privacy.inert,true);
    assert.equal(localApply.inert,false);
    assert.deepEqual(control,{disabled:true,value:'draft'});
    syncKeyboardHiddenActions(doc,false);
    assert.equal(footer.inert,false);
    assert.equal(privacy.inert,false);
});
