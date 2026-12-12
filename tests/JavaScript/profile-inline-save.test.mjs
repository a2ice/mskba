import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(
    new URL('../../resources/themes/mskba_app/js/profile-inline-save.js', import.meta.url),
    'utf8',
).replace('export function initProfileInlineSave', 'function initProfileInlineSave');

function fixture() {
    const callbacks = new Map();
    const timers = new Map();
    const calls = [];
    const requests = [];
    let time = 1000;
    let nextId = 1;

    const classList = () => {
        const classes = new Set();
        return {
            toggle(name, enabled) { if (enabled) classes.add(name); else classes.delete(name); },
            contains(name) { return classes.has(name); },
            add(name) { classes.add(name); },
            remove(name) { classes.delete(name); },
        };
    };
    const fields = ['first_name', 'last_name'].map((name, index) => {
        const input = {
            value: ['Alice', 'Jones'][index], disabled: false,
            addEventListener(event, fn) { callbacks.set(name + ':input:' + event, fn); },
        };
        const button = {
            disabled: true, title: '', classList: classList(),
            attributes: {}, setAttribute(key, value) { this.attributes[key] = value; },
            addEventListener(event, fn) { callbacks.set(name + ':save:' + event, fn); },
        };
        const loader = { hidden: true };
        const cooldownHost = {
            attributes: {},
            getAttribute(key) { return this.attributes[key] ?? null; },
            setAttribute(key, value) { this.attributes[key] = value; },
            removeAttribute(key) { delete this.attributes[key]; },
        };
        const countdown = { hidden: true, textContent: '' };
        const error = { hidden: true, textContent: '' };
        const node = {
            dataset: { fieldName: name, savedValue: input.value },
            classList: classList(),
            querySelector(selector) {
                if (selector === 'label') return { firstChild: { textContent: name } };
                return ({
                    '[data-inline-profile-input]': input,
                    '[data-inline-profile-save]': button,
                    '[data-inline-profile-loading]': loader,
                    '[data-inline-profile-cooldown]': countdown,
                    '.app-confirmation__input-wrap': cooldownHost,
                    '[data-inline-profile-error]': error,
                })[selector] || null;
            },
        };
        return { input, button, loader, countdown, cooldownHost, error, node };
    });
    const allButton = {
        disabled: true, textContent: 'Сохранить всё',
        addEventListener(event, fn) { callbacks.set('save-all:' + event, fn); },
    };
    const feedback = { textContent: '', classList: classList() };
    const card = { classList: classList(), setAttribute() {} };
    const form = {
        action: '/account/profile',
        dataset: { saveUrl: '/account/profile' },
        querySelector(selector) {
            return ({
                '[data-inline-profile-save-all]': allButton,
                '[data-inline-profile-feedback]': feedback,
                'input[name="_token"]': { value: 'csrf' },
            })[selector] || null;
        },
        querySelectorAll() { return fields.map(field => field.node); },
        closest() { return card; },
    };
    const context = {
        Date: { now: () => time },
        setInterval(callback, delay) {
            const id = nextId++;
            timers.set(id, { callback, delay });
            return id;
        },
        clearInterval(id) { timers.delete(id); },
        fetch(url, params) {
            calls.push({ url, params, body: JSON.parse(params.body) });
            return new Promise((resolve, reject) => requests.push({ resolve, reject }));
        },
    };
    runInNewContext(source + '\nthis.init = initProfileInlineSave;', context);
    const editor = context.init(form);
    const tick = ms => {
        time += ms;
        for (const { callback } of [...timers.values()]) callback();
    };
    const update = (field, value) => {
        fields[field].input.value = value;
        callbacks.get(fields[field].node.dataset.fieldName + ':input:input')();
    };
    const finish = async (data, ok = true) => {
        const request = requests.shift();
        assert.ok(request, 'a request was started');
        request.resolve({
            ok,
            json: async () => data,
        });
        for (let i = 0; i < 5; i++) await Promise.resolve();
    };
    return { fields, editor, allButton, feedback, update, finish, tick, calls, timers, callbacks };
}

test('successful save prevents duplicate requests until cooldown expires', async () => {
    const f = fixture();
    f.update(0, 'Alicia');
    const pending = f.editor.save([f.editor.states[0]]);
    await f.editor.save([f.editor.states[0]]);
    assert.equal(f.calls.length, 1);
    await f.finish({ values: { first_name: 'Alicia' } });
    await pending;
    f.update(0, 'Alicia V2');
    await f.editor.save([f.editor.states[0]]);
    assert.equal(f.calls.length, 1);
    f.tick(5000);
    const retry = f.editor.save([f.editor.states[0]]);
    assert.equal(f.calls.length, 2);
    assert.deepEqual(f.calls[1].body, { first_name: 'Alicia V2' });
    await f.finish({ values: { first_name: 'Alicia V2' } });
    await retry;
});

test('cooldown on one field does not block saving other fields in bulk', async () => {
    const f = fixture();
    f.update(0, 'Alicia');
    let pending = f.editor.save([f.editor.states[0]]);
    await f.finish({ values: { first_name: 'Alicia' } });
    await pending;
    f.update(0, 'Alicia V2');
    f.update(1, 'Smith');
    assert.equal(f.allButton.disabled, false);
    pending = f.editor.save(f.editor.states.filter(f.editor.dirty), true);
    assert.deepEqual(f.calls[1].body, { last_name: 'Smith' });
    await f.finish({ values: { last_name: 'Smith' } });
    await pending;
});

test('server validation failure permits retry with corrected value', async () => {
    const f = fixture();
    f.update(0, 'bad');
    const pending = f.editor.save([f.editor.states[0]]);
    await f.finish({ errors: { first_name: ['Invalid value'] } }, false);
    await pending;
    f.update(0, 'Alicia');
    const retry = f.editor.save([f.editor.states[0]]);
    assert.equal(f.calls.length, 2);
    assert.deepEqual(f.calls[1].body, { first_name: 'Alicia' });
    await f.finish({ values: { first_name: 'Alicia' } });
    await retry;
});
