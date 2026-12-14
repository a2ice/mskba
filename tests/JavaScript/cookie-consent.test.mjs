import test from 'node:test';
import assert from 'node:assert/strict';
import { initCookieConsent } from '../../resources/themes/mskba_app/js/cookie-consent.js';

function setup({ counterId = '12345678', initialHidden = false, response, failure } = {}) {
    const listeners = {};
    const toasts = [];
    const appended = [];
    const buttons = [{ value: 'rejected', disabled: false }, { value: 'accepted', disabled: false }];
    const error = { hidden: true };
    const form = {
        action: 'https://mskba.ru/cookie-consent',
        addEventListener: (type, fn) => { listeners[type] = fn; },
        querySelectorAll: (selector) => selector === 'button' ? buttons : [],
        querySelector: (selector) => selector === 'input[name="_token"]' ? { value: 'csrf' } : null,
    };
    const banner = {
        hidden: initialHidden,
        dataset: { metrikaCounterId: counterId },
        querySelector: (selector) => ({
            '[data-cookie-consent-form]': form,
            '[data-cookie-consent-error]': error,
        })[selector] ?? null,
    };
    const doc = {
        referrer: '',
        head: { append: (el) => { appended.push(el); } },
        querySelector: (selector) => selector === '[data-cookie-consent-banner]' ? banner : null,
        querySelectorAll: () => [],
        createElement: (name) => ({ tagName: name }),
    };
    const host = {
        location: { href: 'https://mskba.ru/venues' },
        dispatchEvent: (event) => toasts.push(event.detail),
        // Intentionally do not define location.reload: consent must not navigate.
    };
    const requests = [];
    const fetchRequest = async (url, init) => {
        requests.push({ url, init });
        if (failure) throw failure;
        return response || { ok: true, json: async () => ({ analytics: JSON.parse(init.body).analytics }) };
    };
    initCookieConsent(doc, host, fetchRequest);
    const submit = async (choice) => {
        const event = {
            submitter: buttons.find((button) => button.value === choice),
            defaultPrevented: false,
            preventDefault() { this.defaultPrevented = true; },
        };
        await listeners.submit(event);
        return event;
    };
    return { submit, requests, banner, error, buttons, host, toasts, appended };
}

test('both consent choices persist exactly and do not initialize external analytics', async () => {
    for (const choice of ['accepted', 'rejected']) {
        const app = setup();
        const event = await app.submit(choice);
        assert.equal(event.defaultPrevented, true);
        assert.equal(app.requests.length, 1);
        assert.deepEqual(JSON.parse(app.requests[0].init.body), { analytics: choice });
        assert.equal(app.requests[0].init.headers['X-CSRF-TOKEN'], 'csrf');
        assert.equal(app.banner.hidden, true);
        assert.equal(app.banner.dataset.cookieConsentState, choice);
        assert.equal(app.host.disableYaCounter12345678, undefined);
        assert.equal(app.appended.length, 0);
        assert.equal(app.host.ym, undefined);
    }
});

test('server, network and inconsistent response failures never confirm consent and allow retry', async () => {
    for (const options of [
        { response: { ok: false } },
        { failure: new Error('offline') },
        { response: { ok: true, json: async () => ({ analytics: 'rejected' }) } },
    ]) {
        const app = setup(options);
        await app.submit('accepted');
        assert.equal(app.banner.hidden, false);
        assert.equal(app.error.hidden, false);
        assert.deepEqual(app.buttons.map(button => button.disabled), [false, false]);
        assert.equal(app.appended.length, 0);
        assert.equal(app.toasts[0].failed, true);
    }
});

test('revoking consent or running without a configured counter never initializes analytics', async () => {
    const revoked = setup({ initialHidden: true });
    revoked.host.ym = () => {};
    await revoked.submit('rejected');
    assert.equal(revoked.banner.dataset.cookieConsentState, 'rejected');
    assert.equal(revoked.host.disableYaCounter12345678, undefined);
    assert.equal(revoked.appended.length, 0);
    const unconfigured = setup({ counterId: '' });
    await unconfigured.submit('accepted');
    assert.equal(unconfigured.banner.dataset.cookieConsentState, 'accepted');
    assert.equal(unconfigured.appended.length, 0);
});
