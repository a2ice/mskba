import test from 'node:test';
import assert from 'node:assert/strict';
import {fixedQuoteRange,quoteSelection} from '../../resources/themes/mskba_app/js/schedule-studio/quote-selection.js';

const date='2026-12-07';
const slot=(start,status='available',extra={})=>({date,start,end:start+30,status,selectable:status==='available',stale:false,inquiryAllowed:false,...extra});
const day=(slots,extra={})=>({date,courtId:42,step:30,minimum:60,maximum:120,bookingEnabled:true,slots:new Map(slots.map(s=>[s.start,s])),...extra});

test('one click selects exactly the existing contracted duration',()=>{
    const d=day([slot(600),slot(630),slot(660),slot(690)]);
    assert.deepEqual(fixedQuoteRange(d,600,90),[600,630,660]);
    assert.deepEqual(fixedQuoteRange(d,630,60),[630,660]);
    assert.equal(quoteSelection(d,fixedQuoteRange(d,600,90)).duration,90);
});
test('a move never selects inquiry, booked, closed, missing or stale time',()=>{
    for(const blocked of [slot(630,'unknown',{inquiryAllowed:true}),slot(630,'requestable',{selectable:true,inquiryAllowed:true}),slot(630,'booked'),slot(630,'unavailable'),slot(630,'available',{stale:true,inquiryAllowed:true}),slot(660)]){
        assert.deepEqual(fixedQuoteRange(day([slot(600),blocked]),600,60),[]);
    }
});
test('duration and current step must match without rounding or exceeding the day',()=>{
    const d=day([slot(600),slot(630),slot(660),slot(690),slot(1410)]);
    for(const [start,duration] of [[600,45],[610,60],[600,30],[600,150],[1410,60],[-30,60],[600,0],[600,1441]])assert.deepEqual(fixedQuoteRange(d,start,duration),[]);
    assert.deepEqual(fixedQuoteRange({...d,bookingEnabled:false},600,60),[]);
    assert.deepEqual(fixedQuoteRange(null,600,60),[]);
});
test('midnight can be the exclusive end of the original duration',()=>{
    assert.deepEqual(fixedQuoteRange(day([slot(1380),slot(1410)]),1380,60),[1380,1410]);
});
