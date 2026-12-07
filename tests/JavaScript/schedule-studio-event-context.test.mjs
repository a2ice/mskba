import test from 'node:test';
import assert from 'node:assert/strict';
import {resolveEventPane} from '../../resources/themes/mskba_app/js/schedule-studio/event-context.js';

const base='https://dev.mskba.ru/venues/42';
const pane=(id,url)=>({dataset:{venuePlayPane:String(id),eventPageUrl:url}});
const a=pane(12,'/events/12-training'),b=pane(123,'/events/123-game');

test('calendar opens the exact locally rendered event for discussion and RSVP',()=>{
    for(const intent of ['discussion','confirmed','tentative']){
        assert.equal(resolveEventPane([a,b],'https://dev.mskba.ru/events/123-game',intent,base),b);
        assert.equal(resolveEventPane([a,b],'/events/12-training',intent,base),a);
    }
});
test('unknown, ambiguous and malformed contexts fall back without selecting another event',()=>{
    for(const url of ['/events/12','/events/12-training/','/events/123','/events/999','/events/12-training?next=x','/events/12-training#event-discussion','https://other.example/events/12-training','https://name@dev.mskba.ru/events/12-training','javascript:alert(1)','',null]){
        assert.equal(resolveEventPane([a,b],url,'discussion',base),null);
    }
    assert.equal(resolveEventPane([a,b],a.dataset.eventPageUrl,'left',base),null);
    assert.equal(resolveEventPane([a,pane(99,a.dataset.eventPageUrl)],a.dataset.eventPageUrl,'discussion',base),null);
    assert.equal(resolveEventPane([pane(0,'/events/0')],'/events/0','discussion',base),null);
});
