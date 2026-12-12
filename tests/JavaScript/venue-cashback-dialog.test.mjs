import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../resources/themes/mskba_app/js/venue-detail.js', import.meta.url), 'utf8');
const marker = '// Acknowledge the cashback offer per venue';
assert.ok(source.includes(marker));
function mount(storage = new Map(), venueId = '26') {
    const button = () => ({listeners:{}, addEventListener(type, fn){this.listeners[type]=fn;}});
    const close = button(), understood = button(), rent = button();
    const dialog = {...button(), dataset:{venueCashback:venueId}, open:false,
        showModal(){this.open=true;}, close(){this.open=false;},
        querySelector(){return close;}, querySelectorAll(){return [understood,rent];}};
    runInNewContext(source.slice(source.indexOf(marker)), {
        document:{querySelector:selector=>selector==='[data-venue-cashback]'?dialog:null},
        window:{setTimeout:fn=>fn()},
        location:{hash:''}, gameHash:'#game',
        localStorage:{getItem:key=>storage.get(key),setItem:(key,value)=>storage.set(key,value)},
    });
    return {dialog,close,understood,rent,storage};
}
test('cross and backdrop dismiss without acknowledgement; next visit still shows offer',()=>{
    const first=mount();
    assert.equal(first.dialog.open,true);
    first.close.listeners.click();
    assert.equal(first.dialog.open,false);
    assert.equal(first.storage.size,0);
    const second=mount(first.storage);
    assert.equal(second.dialog.open,true);
    second.dialog.listeners.pointerdown({target:second.dialog});
    second.dialog.listeners.pointerup({target:second.dialog});
    assert.equal(second.dialog.open,false);
    assert.equal(first.storage.size,0);
});
test('both explicit actions acknowledge only the current venue',()=>{
    const first=mount();
    first.understood.listeners.click();
    assert.equal(first.dialog.open,false);
    assert.equal(mount(first.storage).dialog.open,false);
    const other=mount(first.storage,'27');
    assert.equal(other.dialog.open,true);
    other.rent.listeners.click();
    assert.equal(other.dialog.open,false);
    assert.equal(mount(first.storage,'27').dialog.open,false);
});
