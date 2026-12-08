import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {reconcileSlotPrices} from '../../resources/themes/mskba_app/js/schedule-studio/price-change.js';

const slot=(starts_at,ends_at,price_minor)=>({starts_at,ends_at,price_minor});
test('selected slots receive actual fresh prices, not a division of the quote total',()=>{
    const old=[slot('07:00','07:30',165000),slot('07:30','08:00',165000),slot('08:00','08:30',165000)];
    const fresh=[slot('08:00','08:30',800000),slot('07:30','08:00',165000),slot('07:00','07:30',777700)];
    const update=reconcileSlotPrices(old,fresh,[0,1]);
    assert.deepEqual(update.changed,['07:00']);
    assert.equal(update.slots[0].price_minor,777700);
    assert.equal(update.slots[0].previous_price_minor,165000);
    assert.equal(update.slots[1],old[1]);
    assert.equal(update.slots[2],old[2]);
    assert.equal(reconcileSlotPrices(update.slots,fresh,[0,1]).slots[0].previous_price_minor,165000);
});
test('missing, unknown or mismatched geometry is not treated as a new price',()=>{
    const old=[slot('07:00','07:30',165000)];
    for(const fresh of [[],[slot('07:00','08:00',777700)],[slot('07:00','07:30',null)],[slot('07:00','07:30',-1)]]){
        assert.deepEqual(reconcileSlotPrices(old,fresh,[0]),{slots:old,changed:[]});
    }
});

test('management toolbar and filters stay outside the isolated calendar stacking context',()=>{
    const source=readFileSync(new URL('../../resources/themes/mskba_app/js/schedule-studio/ManagementStudio.vue',import.meta.url),'utf8');
    assert.match(source,/class="management-studio__sticky-bar">[\s\S]*class="management-studio__toolbar"[\s\S]*class="management-studio__controls"[\s\S]*class="management-studio__meta"[\s\S]*<div class="management-studio__workspace"/);
    assert.match(source,/\.management-studio__sticky-bar\{position:sticky;[^}]*z-index:16/);
    assert.match(source,/\.management-studio__workspace\{position:relative;z-index:0;isolation:isolate\}/);
    assert.match(source,/\.management-studio__dropdown\{[^}]*z-index:40/);
    assert.doesNotMatch(source,/Показать расписание/);
});

test('price change uses a separate accessible info trigger and multiline tooltip',()=>{
    const read=path=>readFileSync(new URL('../../'+path,import.meta.url),'utf8');
    const studio=read('resources/themes/mskba_app/js/schedule-studio/ScheduleStudio.vue');
    const info=read('resources/themes/mskba_app/js/schedule-studio/PriceChangeInfo.vue');
    assert.match(studio,/<\/span>\s*<PriceChangeInfo[^>]+previousPriceMinor[\s\S]*?<\/td>/);
    assert.doesNotMatch(studio,/<small[^>]*>Цена изменилась<\/small>/);
    assert.match(info,/type="button"[^>]+aria-describedby[^>]+@click.stop/);
    assert.match(info,/Цена изменилась\\nБыло: [\s\S]+\\nСтало: /);
    assert.match(info,/white-space:pre-line/);
    assert.match(info,/onBeforeUnmount\(\(\)=>control\?\.destroy\(\)\)/);
    assert.match(studio,/selectionInfo.previousTotalMinor/);
});
