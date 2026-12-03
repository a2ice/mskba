import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const read = path => readFileSync(new URL('../../'+path,import.meta.url),'utf8');

test('both portal themes import the shared native date/time control contract',()=>{
    for(const theme of ['mskba_app','mskba_dark']){
        assert.match(read('resources/themes/'+theme+'/css/app.css'), /@import ['"]\.\.\/\.\.\/\.\.\/css\/native-datetime-controls\.css['"]/);
    }
    const shared=read('resources/css/native-datetime-controls.css');
    assert.match(shared,/box-sizing:\s*border-box\s*!important/);
    assert.match(shared,/min-inline-size:\s*0\s*!important/);
    assert.match(shared,/max-inline-size:\s*100%\s*!important/);
    assert.match(shared,/::-webkit-date-and-time-value\s*\{[^}]*min-width:\s*0\s*!important/);
    assert.match(shared,/@supports \(-webkit-touch-callout: none\)/);
    assert.match(shared,/contain:\s*inline-size/);
});

test('narrow draft and rental rows use a single column and a consistent control height',()=>{
    const draft=read('resources/views/components/event-draft-panel-styles.blade.php');
    const rental=read('resources/themes/mskba_app/css/venue-detail.css');
    assert.match(draft,/@media\(max-width:639px\)\{\.event-draft-schedule-grid\{grid-template-columns:minmax\(0,1fr\)/);
    assert.match(rental,/@media\(max-width:480px\)\{\.app-rental-search-dialog \.form-row\{grid-template-columns:minmax\(0,1fr\)/);
    assert.match(draft,/\.event-draft-schedule-grid :is\(input\[type=date\],input\[type=time\],select\)\{height:48px;min-height:48px/);
    assert.match(rental,/\.app-rental-search-dialog \.form-row input:is\(\[type=date\],\[type=time\]\)\{height:48px;min-height:48px/);
});
