import test from 'node:test';
import assert from 'node:assert/strict';
import {sectionActivationLine,visibleContentBottom,activeSectionAt,isDocumentEnd} from '../../resources/js/components/section-scrollspy.js';

test('activation advances by a quarter of actual visible content, not window height',()=>{
    assert.equal(sectionActivationLine(160,640),280);
    assert.equal(sectionActivationLine(100,800),275);
    assert.equal(sectionActivationLine(500,400),500);
});
test('fixed footer and mobile dock exclude covered content from activation viewport',()=>{
    const rect=(top,bottom)=>({getBoundingClientRect:()=>({top,bottom,height:bottom-top}),getClientRects:()=>[{}]});
    const doc={querySelectorAll:()=>[rect(710,800)]};
    assert.equal(visibleContentBottom({innerHeight:800},doc,rect(640,704)),640);
    assert.equal(visibleContentBottom({innerHeight:800},doc),710);
    assert.equal(visibleContentBottom({innerHeight:800,visualViewport:{offsetTop:0,height:500}},doc),500);
});
test('select next section early, preserve first and reach final short section at page end',()=>{
    const panel=(top,hidden=false)=>({hidden,getBoundingClientRect:()=>({top}),getClientRects:()=>[{}]});
    const first=panel(-400),second=panel(250),third=panel(650),hidden=panel(260,true);
    const sections=[first,second,hidden,third];
    assert.equal(activeSectionAt(sections,280),second);
    assert.equal(activeSectionAt(sections,160),first);
    assert.equal(activeSectionAt(sections,280,true),third);
    assert.equal(isDocumentEnd({}, {scrollingElement:{scrollHeight:1000,clientHeight:800,scrollTop:199}}),true);
    assert.equal(isDocumentEnd({}, {scrollingElement:{scrollHeight:800,clientHeight:800,scrollTop:0}}),false);
});
