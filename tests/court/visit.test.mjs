import test from 'node:test';
import assert from 'node:assert/strict';
import {createCourtVisit} from '../../resources/themes/mskba_app/js/court-visit.js';

test('rapid close and re-entry keep ordered actions on their own visit',async()=>{
    let id=0;
    const calls=[];
    const visit=createCourtVisit(new EventTarget(),15, async(c,p)=>{
        calls.push([c,p.op,p.visit,p.event_id]);
        return {visit:p.visit??++id};
    });
    visit.enter('court');
    visit.action('flyer',12);
    visit.exit('close');
    visit.exit('close');
    visit.enter('venue_page');
    await visit.action('going',14);
    assert.deepEqual(calls,[[15,'enter',undefined,undefined],[15,'flyer',1,12],
        [15,'exit',1,undefined],[15,'enter',undefined,undefined],[15,'going',2,14]]);
});
