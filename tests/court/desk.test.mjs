import test from 'node:test';
import assert from 'node:assert/strict';
import {periods,queryFor} from '../../resources/themes/mskba_app/js/court-desk-time.js';
const slot=(starts_at,ends_at,status='available',stale=false)=>({starts_at,ends_at,status,selectable:true,stale});
const day={slots:[slot('09:00','09:30'),slot('09:30','10:00'),slot('10:00','10:30','booked'),slot('11:00','11:30','requestable')]};
test('point belongs to next slot on boundary',()=>{
    assert.equal(periods(day,{start:'10:00'})[0].status,'Занято');
    assert.deepEqual(periods(day,{start:'10:30'}),[]);
});
test('partial overlaps, gaps and requests remain distinct',()=>{
    assert.deepEqual(periods(day,{start:'09:15',end:'11:15'}),[
        {start:'09:15',end:'10:00',status:'Свободно'},
        {start:'10:00',end:'10:30',status:'Занято'},
        {start:'10:30',end:'11:00',status:'Нет данных'},
        {start:'11:00',end:'11:15',status:'По запросу'}]);
});
test('snapshot and per-interval freshness',()=>{
    for(const flags of [{stale:true},{refresh_state:'failed'},{occupancy_requires_confirmation:true}]){
        assert.equal(periods({...day,...flags},{start:'09:00'})[0].status,'Нужно уточнить');
    }
    const partial={freshness_mode:'interval',stale:true,slots:[slot('09:00','09:30'),slot('09:30','10:00','available',true)]};
    assert.deepEqual(periods(partial,{start:'09:00',end:'10:00'}).map(s=>s.status),['Свободно','Нужно уточнить']);
});
test('midnight is end of day',()=>assert.deepEqual(periods({slots:[slot('23:30','00:00')]},{start:'23:55',end:'00:00'}),
    [{start:'23:55',end:'24:00',status:'Свободно'}]));
test('date range and court scope validated before request',()=>{
    const info={today:'2026-12-16',court:15,scopes:{whole:'Зал'}};
    const values={date:info.today,scope:'whole',until:'2026-12-24'};
    assert.equal(queryFor(info,values).get('venue_court_id'),'15');
    for(const invalid of [{until:'2026-12-25'},{date:'2026-12-15'},{scope:'half_a'},{start:'13:00',end:'11:00'},{end:'12:00'}]){
        assert.throws(()=>queryFor(info,{...values,...invalid}));
    }
});
