import test from 'node:test';
import assert from 'node:assert/strict';
import { bindFlashBannerDismissal } from '../../resources/js/flash-banner.js';

test('success flash dismissal is delegated, idempotent and only removes its own banner', () => {
    const attributes = new Set();
    const handlers = [];
    const doc = {
        documentElement: {
            hasAttribute: key => attributes.has(key),
            setAttribute: key => attributes.add(key),
        },
        addEventListener(type, handler) {
            assert.equal(type, 'click');
            handlers.push(handler);
        },
    };
    bindFlashBannerDismissal(doc);
    bindFlashBannerDismissal(doc);
    assert.equal(handlers.length, 1);
    let removed = 0;
    let prevented = 0;
    const event = button => ({
        target: { closest: () => button },
        preventDefault: () => prevented++,
    });
    handlers[0](event(null));
    handlers[0](event({ closest: () => null }));
    assert.equal(removed, 0);
    assert.equal(prevented, 0);
    handlers[0](event({ closest: selector => {
        assert.equal(selector, '[data-flash-banner]');
        return { remove: () => removed++ };
    }}));
    assert.equal(removed, 1);
    assert.equal(prevented, 1);
});
