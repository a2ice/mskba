import test from 'node:test';
import assert from 'node:assert/strict';
import {formatExternalAmount as format,parseExternalAmount as parse} from '../../resources/themes/mskba_app/js/schedule-studio/external-rental-amount.js';
test('external rental price preserves zero, unknown and exact minor units',()=>{
    assert.equal(format(null,'RUB'),'');assert.equal(format(0,'RUB'),'0.00');
    assert.equal(parse('7000,05','RUB'),700005);assert.equal(format(700005,'RUB'),'7000.05');
    assert.equal(parse('0','RUB'),0);
});
test('external rental price follows currency exponent and rejects invalid precision',()=>{
    assert.equal(parse('12.345','KWD'),12345);assert.equal(format(12345,'KWD'),'12.345');
    assert.equal(parse('12','JPY'),12);assert.throws(()=>parse('12.1','JPY'));
    for(const value of ['1.001','-1','1e3','1,2.3','', '10000000000'])assert.throws(()=>parse(value,'RUB'));
    assert.throws(()=>parse('10','rub'));
});
