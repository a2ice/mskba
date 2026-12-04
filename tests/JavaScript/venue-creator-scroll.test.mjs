import test from 'node:test';
import assert from 'node:assert/strict';
import { resolveVenueDock } from '../../resources/themes/mskba_app/js/venue-creator-scroll.js';

const mobile = {initialTop: 180, initialHeight: 220, dockHeight: 132, summaryHeight: 86, endBottom: 486, offset: 92};
const near = (a,b) => assert.ok(Math.abs(a-b)<0.001, `${a} != ${b}`);

test('mobile waits for the entire model and summary before docking', () => {
    const initial = resolveVenueDock({...mobile, heroTop: mobile.offset});
    assert.equal(initial.progress,0);
    assert.equal(initial.trackTop,180);
    assert.equal(initial.groupHeight,306);
    assert.equal(initial.range,268);
    const previousThreshold = resolveVenueDock({...mobile, heroTop: mobile.offset-mobile.initialTop});
    assert.ok(previousThreshold.progress<1);
    assert.ok(previousThreshold.modelHeight>mobile.dockHeight);
    assert.ok(mobile.offset-mobile.initialTop+previousThreshold.trackTop>mobile.offset);
    const end = resolveVenueDock({...mobile, heroTop: mobile.offset-initial.range});
    assert.equal(end.progress,1);
    assert.equal(end.groupHeight,218);
    near(mobile.offset-initial.range+end.trackTop,mobile.offset);
    near(end.trackTop+end.groupHeight,mobile.endBottom);
});

test('preview and summary remain continuous on forward and reverse scroll', () => {
    let last = Infinity;
    for(let i=0;i<=268;i++){
        const d=resolveVenueDock({...mobile,heroTop:mobile.offset-i});
        const top=mobile.offset-i+d.trackTop;
        assert.ok(top<=last+0.001);
        assert.ok(top>=mobile.offset-0.001);
        near(d.trackTop+d.groupHeight,mobile.endBottom);
        last=top;
    }
    const a=resolveVenueDock({...mobile,heroTop:mobile.offset-90});
    const b=resolveVenueDock({...mobile,heroTop:mobile.offset-90});
    assert.deepEqual(a,b);
});

test('desktop and tablet share the same final geometry; reduced motion uses endpoint', () => {
    const desktop={initialTop:15,initialHeight:400,dockHeight:170,summaryHeight:58,endBottom:414,offset:132};
    const initial=resolveVenueDock({...desktop,heroTop:132});
    const end=resolveVenueDock({...desktop,heroTop:132-initial.range});
    assert.equal(end.progress,1);
    near(end.trackTop+end.groupHeight,desktop.endBottom);
    const reduced=resolveVenueDock({...desktop,heroTop:132-initial.range/2,reducedMotion:true});
    assert.equal(reduced.p,0);
    assert.equal(reduced.modelHeight,400);
});


test('header clearance is internal padding without changing the prior docking point', () => {
    const padded={...mobile,offset:mobile.offset-12,dockPadding:12};
    const oldEnd=resolveVenueDock({...mobile,heroTop:mobile.offset-268});
    const end=resolveVenueDock({...padded,heroTop:mobile.offset-268});
    assert.equal(end.progress,1);
    assert.equal(end.paddingTop,12);
    assert.equal(end.groupHeight,oldEnd.groupHeight+12);
    near(mobile.offset-268+end.trackTop,padded.offset);
    near(mobile.offset-268+end.trackTop+end.paddingTop,mobile.offset);
    near(end.trackTop+end.groupHeight,mobile.endBottom);
    for (let i=0;i<=end.range;i++) {
        const d=resolveVenueDock({...padded,heroTop:padded.offset-i});
        near(d.trackTop+d.groupHeight,mobile.endBottom);
    }
});

test('without summary the model docks at the hero bottom and tabs fit below it', () => {
    const input={initialTop:130,initialHeight:210,dockHeight:130,summaryHeight:0,endBottom:356,offset:44,dockPadding:12};
    const first=resolveVenueDock({...input,heroTop:44});
    const last=resolveVenueDock({...input,heroTop:44-first.range});
    assert.equal(first.progress,0);
    assert.equal(last.progress,1);
    assert.equal(last.groupHeight,142);
    near(last.trackTop+last.groupHeight,input.endBottom);
    for(let i=0;i<=first.range;i++){
        const d=resolveVenueDock({...input,heroTop:44-i});
        assert.ok(44-i+d.trackTop>=44-0.001);
    }
});
