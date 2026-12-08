import test from 'node:test';
import assert from 'node:assert/strict';
import {quoteSlotAllowed,toggleQuoteSlot,quoteSelection} from '../../resources/themes/mskba_app/js/schedule-studio/quote-selection.js';

const date='2026-12-07';
const slot=(start,status='available',extra={})=>({date,start,end:start+30,status,selectable:status==='available',stale:false,inquiryAllowed:false,...extra});
const day=(slots,extra={})=>({date,courtId:42,step:30,minimum:60,maximum:120,bookingEnabled:true,slots:new Map(slots.map(s=>[s.start,s])),...extra});

test('confirmed contiguous range transfers time and duration only',()=>{
    const d=day([slot(600),slot(630),slot(660)]);
    assert.equal(quoteSelection(d,[600]),null);
    assert.deepEqual(quoteSelection(d,[630,600]),{courtId:'42',date,startsAt:date+'T10:00',duration:60,inquiry:false});
    assert.equal(quoteSelection(d,[600,660]),null);
    assert.equal(quoteSelection(d,[600,600]),null);
});
test('unknown or stale intervals require explicit server inquiry permission',()=>{
    const unknown=slot(630,'unknown',{inquiryAllowed:true});
    const d=day([slot(600),unknown]);
    assert.equal(quoteSelection(d,[600,630]).inquiry,true);
    assert.equal(quoteSlotAllowed(slot(630,'unknown')),false);
    assert.equal(quoteSlotAllowed(slot(630,'available',{stale:true})),false);
    assert.equal(quoteSlotAllowed(slot(630,'available',{stale:true,inquiryAllowed:true})),true);
    assert.equal(quoteSlotAllowed(slot(630,'booked',{inquiryAllowed:true})),false);
    assert.equal(quoteSlotAllowed(slot(630,'unavailable',{inquiryAllowed:true})),false);
});
test('selection honors duration limits, gaps and changes in date or permission',()=>{
    const d=day([slot(600),slot(630),slot(660),slot(690),slot(720)]);
    assert.equal(quoteSelection(d,[600,630,660,690,720]),null);
    assert.equal(quoteSelection({...d,bookingEnabled:false},[600,630]),null);
    assert.equal(quoteSelection(day([slot(600),slot(630,'available',{date:'2026-12-08'})]),[600,630]),null);
    assert.equal(quoteSelection(day([slot(600),slot(630,'available',{end:660+30})]),[600,630]),null);
});
test('toggle extends adjacent slots, resets at gaps, caps maximum, and removes edges',()=>{
    const d=day([slot(600),slot(630),slot(660),slot(690),slot(720),slot(780),slot(810,'booked')]);
    assert.deepEqual(toggleQuoteSlot(d,[],600),[600]);
    assert.deepEqual(toggleQuoteSlot(d,[630],600),[600,630]);
    assert.deepEqual(toggleQuoteSlot(d,[600,630],660),[600,630,660]);
    assert.deepEqual(toggleQuoteSlot(d,[600,630,660,690],720),[720]);
    assert.deepEqual(toggleQuoteSlot(d,[600,630],780),[780]);
    assert.deepEqual(toggleQuoteSlot(d,[600,630],810),[600,630]);
    assert.deepEqual(toggleQuoteSlot(d,[600,630,660],630),[630]);
    assert.deepEqual(toggleQuoteSlot(d,[600,630],600),[630]);
});
test('requestable time never becomes a confirmed quote selection',()=>{
    assert.equal(quoteSlotAllowed(slot(600,'requestable',{selectable:true})),false);
    const d=day([slot(600,'requestable',{selectable:true,inquiryAllowed:true}),slot(630)]);
    assert.equal(quoteSelection(d,[600,630]).inquiry,true);
});
