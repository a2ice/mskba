import test from 'node:test';
import assert from 'node:assert/strict';
import {projectIntegrationPreview} from '../../resources/themes/mskba_app/js/schedule-studio/integration-preview.js';
const expected={venueId:'1',courtId:'2',date:'2026-11-13',start:420,step:30,scope:'cell'};
const value=(status,price_minor)=>({status,price_minor});
const fixture=()=>({venue_id:1,court_id:2,scope:'cell',step:30,provider:'FindSport',currency:'RUB',current_currency:'RUB',
    from:expected.date,to:expected.date,start:420,end:450,coverage_from:expected.date,coverage_to:'2026-11-19',
    observed_at:'2026-11-13T10:00:00Z',previous_observed_at:'2026-11-13T09:00:00Z',complete:true,apply_supported:false,
    rows:[{date:expected.date,start:420,end:450,current:value('available',162500),previous_source:value('available',162500),
        incoming:value('booked',175000),changed:true,protected:true,protection:'booking'}]});
test('preview distinguishes current effective state and source evidence without issuing an apply capability',()=>{
    const result=projectIntegrationPreview(fixture(),expected);
    assert.equal(result.rows[0].current.price,162500);
    assert.equal(result.rows[0].incoming.status,'booked');
    assert.equal(result.rows[0].protected,true);
    assert.equal(result.rows[0].changed,true);
});
test('preview rejects wrong court, range, geometry, prices and unexpected mutation capability',()=>{
    for(const mutate of [
        f=>f.court_id=3,f=>f.rows[0].start=450,f=>f.rows[0].incoming.price_minor=-1,
        f=>f.rows.push({...f.rows[0]}),f=>f.from='2026-11-14',f=>f.apply_supported=true
    ]){
        const f=fixture();mutate(f);assert.throws(()=>projectIntegrationPreview(f,expected));
    }
});
test('unknown outside coverage remains unknown rather than free',()=>{
    const f=fixture();f.rows[0].incoming=value('unknown',null);f.complete=false;
    const result=projectIntegrationPreview(f,expected);
    assert.equal(result.rows[0].incoming.status,'unknown');assert.equal(result.rows[0].incoming.price,null);
});

test('only an exact server-issued eligible plan grants a one-time apply token',()=>{
    const f=fixture();
    f.rows[0].protected=false;f.rows[0].eligible=true;f.apply_supported=true;f.eligible_count=1;
    f.preview_token='01234567-89ab-4def-8123-456789abcdef';
    const result=projectIntegrationPreview(f,expected);
    assert.equal(result.eligibleCount,1);assert.equal(result.previewToken,f.preview_token);
    f.rows[0].protected=true;assert.throws(()=>projectIntegrationPreview(f,expected));
    f.rows[0].protected=false;f.preview_token='not-a-token';assert.throws(()=>projectIntegrationPreview(f,expected));
});

test('unchanged but expired source observation is eligible for explicit reconfirmation',()=>{
    const f=fixture();
    f.rows[0].protected=false;f.rows[0].eligible=true;f.rows[0].changed=false;f.rows[0].refresh_needed=true;
    f.apply_supported=true;f.eligible_count=1;f.preview_token='01234567-89ab-4def-8123-456789abcdef';
    assert.equal(projectIntegrationPreview(f,expected).rows[0].refreshNeeded,true);
    f.rows[0].refresh_needed=false;assert.throws(()=>projectIntegrationPreview(f,expected));
});

test('Campus preview uses the same contract and rejects a different active provider',()=>{
    const f=fixture();f.provider='Campus';f.rows[0].incoming=value('unavailable',237500);
    const result=projectIntegrationPreview(f,{...expected,provider:'Campus'});
    assert.equal(result.provider,'Campus');
    assert.equal(result.rows[0].incoming.price,237500);
    assert.throws(()=>projectIntegrationPreview(f,{...expected,provider:'FindSport'}));
});
