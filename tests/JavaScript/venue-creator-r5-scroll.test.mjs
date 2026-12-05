import test from 'node:test';
import assert from 'node:assert/strict';
import {resolveVenueR5Dock} from '../../resources/themes/mskba_app/js/venue-creator-scroll.js';
const heroAnchor={left:600,top:100,width:700,height:457};
const previewAnchor={left:40,top:120,width:740,height:460};
const base={header:60,heroTop:120,heroHeight:310,tabsTop:460,heroAnchor,previewAnchor};
test('r5: static hero and measured dock exact endpoints',()=>{
    assert.deepEqual(resolveVenueR5Dock(base),{progress:0,rect:heroAnchor});
    assert.deepEqual(resolveVenueR5Dock({...base,tabsTop:60}),{progress:1,rect:previewAnchor});
});
test('r5: expanded and reduced-motion preview',()=>{
    assert.deepEqual(resolveVenueR5Dock({...base,expanded:true}).rect,previewAnchor);
    const middle={...base,heroTop:-78,tabsTop:320};
    const mid=resolveVenueR5Dock(middle);
    assert.ok(mid.progress>0&&mid.progress<1);
    assert.ok(mid.rect.left<heroAnchor.left&&mid.rect.left>previewAnchor.left);
    assert.deepEqual(resolveVenueR5Dock({...middle,reducedMotion:true}).rect,previewAnchor);
});
