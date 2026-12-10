import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../resources/js/invitation-row-highlight.js', import.meta.url), 'utf8').replace('export function', 'function');
function fixture(hash = '#sent-invitation-8') {
    class Target {
        listeners = {};
        addEventListener(name, fn) { this.listeners[name] = fn; }
        removeEventListener(name) { delete this.listeners[name]; }
        fire(name, event = {}) { this.listeners[name]?.(event); }
    }
    const root = new Target(), lists = new Target(), document = new Target(), window = new Target();
    const location = new URL('https://mskba.test/event/invitations'+hash);
    function makeRow(id) {
        const row = {id, marked:false, rect:{top:200,bottom:260},
            classList:{toggle(name, active){ row.marked = active; }},
            closest(){return row;}, contains(target){return target === row || target === row.child;},
            getBoundingClientRect(){return row.rect;}};
        row.child = {closest(){return row;}};
        return row;
    }
    let rows = [makeRow('sent-invitation-8'), makeRow('sent-invitation-9')];
    lists.querySelectorAll = () => rows;
    lists.querySelector = selector => rows.find(row => '#'+row.id === selector);
    window.innerHeight = 800;
    window.matchMedia = () => ({matches:true});
    const result = runInNewContext(source+'\ninitInvitationRowHighlight(root, lists);', {root, lists, document, window, location, URL});
    function click(id) {root.fire('click', {target:{closest(){return {href:location.origin+location.pathname+'#'+id};}},button:0});}
    return {root, lists, document, window, location, result, get row(){return rows[0];}, get second(){return rows[1];}, click,
        replace(){rows = rows.map(row=>makeRow(row.id));result.sync();}};
}

test('mouse leaving the row clears highlight; moving among children does not', () => {
    const f = fixture();
    assert.equal(f.row.marked,true);
    f.lists.fire('pointerout',{target:f.row,relatedTarget:f.row.child,pointerType:'mouse'});
    assert.equal(f.row.marked,true);
    f.lists.fire('pointerout',{target:f.row.child,relatedTarget:f.second,pointerType:'mouse'});
    assert.equal(f.row.marked,false);
    f.replace();
    assert.equal(f.row.marked,false,'realtime replacement must not restore a dismissed highlight');
    f.click(f.row.id);
    assert.equal(f.row.marked,true,'same anchor can reactivate');
    f.replace();
    assert.equal(f.row.marked,true,'realtime replacement preserves an active highlight');
});

test('touch end, outside tap, and scrolling away dismiss the highlight', () => {
    const f = fixture();
    f.lists.fire('pointerup',{target:f.row.child,pointerType:'touch'});
    assert.equal(f.row.marked,false);
    f.click(f.row.id);
    f.document.fire('pointerdown',{target:f.second,pointerType:'touch'});
    assert.equal(f.row.marked,false);
    f.click(f.row.id);
    f.row.rect={top:-70,bottom:-10};
    f.document.fire('scroll');
    assert.equal(f.row.marked,false);
});

test('hash navigation activates only the targeted invitation',()=>{
    const f=fixture('');
    assert.equal(f.row.marked,false);
    f.location.hash='#sent-invitation-9';
    f.window.fire('hashchange');
    assert.equal(f.second.marked,true);
    f.location.hash='#other';
    f.window.fire('hashchange');
    assert.equal(f.second.marked,false);
    f.result.dispose();
    assert.equal(Object.keys(f.lists.listeners).length,0);
});

test('mobile anchor travel does not dismiss a row before it first enters the viewport',()=>{
    const f=fixture('');
    f.row.rect={top:1000,bottom:1060};
    f.click(f.row.id);
    f.document.fire('scroll');
    assert.equal(f.row.marked,true);
    f.row.rect={top:200,bottom:260};
    f.document.fire('scroll');
    f.row.rect={top:-70,bottom:-10};
    f.document.fire('scroll');
    assert.equal(f.row.marked,false);
});
