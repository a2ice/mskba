import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../resources/themes/mskba_app/js/contracts-workspace.js', import.meta.url), 'utf8');
test('native venue contract dialog opens only on its button and closes on close button', () => {
    const listeners = {};
    const calls = [];
    const dialog = { showModal: () => calls.push('open'), close: () => calls.push('close') };
    runInNewContext(source, {
        document: {
            addEventListener: (event, fn) => {
                (listeners[event] ||= []).push(fn);
            },
            getElementById: id => id === 'venue-contract-7' ? dialog : null,
            querySelectorAll: () => [],
        },
    });
    const button = { getAttribute: () => 'venue-contract-7' };
    listeners.click[0]({ target: { closest: selector => selector === '[data-contract-dialog-open]' ? button : null } });
    assert.deepEqual(calls, ['open']);
    listeners.click[0]({ target: {
        closest: selector => selector === '[data-contract-dialog-close]' ? { closest: () => dialog } : null,
    } });
    assert.deepEqual(calls, ['open', 'close']);
});

test('contract type changes available statuses without submitting the filter form', () => {
    let selected = 'pending';
    let submits = 0;
    const options = ['', 'active', 'pending', 'draft'].map(value => ({
        value,
        dataset: { venueOnly: ['pending', 'draft'].includes(value) ? '1' : '0' },
        get selected() { return selected === value; },
    }));
    const status = {
        options,
        get value() { return selected; },
        set value(value) { selected = value; },
    };
    let change;
    const type = {
        value: 'venue',
        options: [{value: ''}, {value: 'venue'}, {value: 'event'}],
        addEventListener(event, callback) {
            assert.equal(event, 'change');
            change = callback;
        },
    };
    const form = {
        elements: { namedItem: name => ({ type, status })[name] },
        requestSubmit: () => { submits++; },
        submit: () => { submits++; },
    };
    runInNewContext(source, {
        document: {
            addEventListener() {},
            querySelectorAll: selector => selector === '[data-unified-contract-filters]' ? [form] : [],
        },
    });
    assert.equal(status.value, 'pending');
    assert.equal(options[2].disabled, false);
    type.value = 'event';
    change();
    assert.equal(status.value, '');
    assert.equal(options[2].disabled, true);
    assert.equal(options[2].hidden, true);
    assert.equal(options[1].disabled, false);
    type.value = 'venue';
    change();
    assert.equal(options[2].disabled, false);
    assert.equal(options[3].hidden, false);
    type.value = '';
    type.options = [{value: ''}, {value: 'event'}];
    change();
    assert.equal(options[2].disabled, true);
    assert.equal(submits, 0);
});
