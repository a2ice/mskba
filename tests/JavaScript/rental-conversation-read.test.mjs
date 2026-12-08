import { test } from 'node:test';
import assert from 'node:assert/strict';
import { bindRentalConversationRead } from '../../resources/js/rental-conversation-read.js';

const tick = () => new Promise(resolve => setImmediate(resolve));
function fixture({ focused = true, hidden = false, ok = true, archived = false, observerSupported = true } = {}) {
    const doc = new EventTarget();
    doc.hidden = hidden;
    doc.hasFocus = () => focused;
    const win = new EventTarget();
    const end = {};
    const form = { action: '/read', hidden: false };
    const requests = [];
    let callback;
    let disconnected = false;
    class Observer {
        constructor(fn) { callback = fn; }
        observe() {}
        disconnect() { disconnected = true; }
    }
    const original = globalThis.FormData;
    globalThis.FormData = class { constructor(value) { this.form = value; } };
    bindRentalConversationRead({ form, end: archived ? null : end, doc, win,
        send: async (url, options) => { requests.push({ url, options }); return { ok, redirected: false }; },
        Observer: observerSupported ? Observer : undefined });
    return { doc, win, form, requests, end, enter: ratio => callback?.([{ target: end, isIntersecting: ratio > 0, intersectionRatio: ratio }]),
        focus: () => { focused = true; win.dispatchEvent(new Event('focus')); },
        disconnected: () => disconnected, restore: () => { globalThis.FormData = original; } };
}

test('marks only a fully visible tail in a focused visible tab, once', async () => {
    const f = fixture({ focused: false, hidden: true });
    try {
        f.enter(1); await tick(); assert.equal(f.requests.length, 0);
        f.doc.hidden = false; f.doc.dispatchEvent(new Event('visibilitychange'));
        await tick(); assert.equal(f.requests.length, 0);
        f.enter(0.5); f.focus(); await tick(); assert.equal(f.requests.length, 0);
        f.enter(1); f.enter(1); await tick();
        assert.equal(f.requests.length, 1);
        assert.equal(f.requests[0].options.method, 'POST');
        assert.equal(f.requests[0].options.body.form, f.form);
        assert.equal(f.disconnected(), true);
        f.focus(); await tick(); assert.equal(f.requests.length, 1);
    } finally { f.restore(); }
});

test('failed acknowledgement restores explicit manual form', async () => {
    const f = fixture({ ok: false });
    try {
        assert.equal(f.form.hidden, true);
        f.enter(1); await tick();
        assert.equal(f.form.hidden, false);
        assert.equal(f.disconnected(), true);
    } finally { f.restore(); }
});

test('archived history and unavailable observer never auto acknowledge', () => {
    for (const options of [{ archived: true }, { observerSupported: false }]) {
        const f = fixture(options);
        try {
            assert.equal(f.form.hidden, false);
            assert.equal(f.requests.length, 0);
        } finally { f.restore(); }
    }
});
