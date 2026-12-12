import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const code = readFileSync(new URL('../../resources/themes/mskba_app/js/account-contacts-resend.js', import.meta.url), 'utf8')
    .replace(/^import .*;\n/gm, '');

function harness({ response = { ok: true, status: 200, data: { seconds_left: 60 } }, icon = false, failRefresh = false } = {}) {
    const events = new Map();
    const button = {
        disabled: false, innerHTML: icon ? '<svg></svg>' : '<span>Подтвердить</span>',
        querySelector() { return null; },
        dataset: {}, classList: { contains: () => icon },
        attributes: {},
        setAttribute(name, value) { this.attributes[name] = value; },
        removeAttribute(name) { delete this.attributes[name]; },
    };
    const count = { textContent: '0' };
    const hint = { hidden: true, querySelector: () => count };
    const error = { hidden: true, textContent: '' };
    const row = { querySelector(selector) {
        return selector === '[data-contact-resend-hint]' ? hint : error;
    } };
    const form = {
        isConnected: true, dataset: { cooldownSeconds: '0' }, action: '/account/contacts/123/verification',
        closest: () => row,
        querySelector: () => button,
        addEventListener(event, handler) { events.set(event, handler); },
    };
    let requests = [], refreshes = 0;
    const scope = {
        document: {
            querySelector(selector) { return selector === 'meta[name="csrf-token"]' ? { content: 'test-csrf' } : null; },
            querySelectorAll: () => [form],
            addEventListener() {},
        },
        createContactResendCooldown(callback) {
            let remaining = 0;
            return {
                set(seconds) { remaining = Number(seconds); callback(remaining); },
                get secondsLeft() { return remaining; },
                dispose() {},
            };
        },
        async refreshAccountContactsList() {
            refreshes++;
            if (failRefresh) throw new Error('refresh unavailable');
        },
        async fetch(url, options) {
            requests.push({ url, options });
            return { ok: response.ok, status: response.status, json: async () => response.data };
        },
        Map, Number, Math, Object, Event: class {},
    };
    runInNewContext(code, scope);
    return {
        button, count, hint, error, requests, refreshes: () => refreshes,
        async submit() {
            let prevented = false;
            await events.get('submit')({ preventDefault() { prevented = true; } });
            assert.equal(prevented, true);
        },
    };
}

test('verification requests use authenticated AJAX and prevent resend during server cooldown', async () => {
    for (const response of [
        { ok: true, status: 200, data: { seconds_left: 60 } },
        { ok: false, status: 429, data: { seconds_left: 34 } },
    ]) {
        const h = harness({ response });
        await h.submit();
        await h.submit();
        assert.equal(h.requests.length, 1);
        assert.equal(h.requests[0].url, '/account/contacts/123/verification');
        assert.equal(h.requests[0].options.method, 'POST');
        assert.equal(h.requests[0].options.headers.Accept, 'application/json');
        assert.equal(h.requests[0].options.headers['X-CSRF-TOKEN'], 'test-csrf');
        assert.equal(h.refreshes(), 1);
    }
});

test('failed delivery permits retry without treating contact as successfully updated', async () => {
    const h = harness({ response: { ok: false, status: 503, data: { message: 'Delivery failed' } } });
    await h.submit();
    assert.equal(h.refreshes(), 0);
    await h.submit();
    assert.equal(h.requests.length, 2);
    assert.equal(h.refreshes(), 0);
});

test('successful delivery with failed refresh still prevents duplicate code requests', async () => {
    const h = harness({ failRefresh: true });
    await h.submit();
    await h.submit();
    assert.equal(h.requests.length, 1);
    assert.equal(h.refreshes(), 1);
});
