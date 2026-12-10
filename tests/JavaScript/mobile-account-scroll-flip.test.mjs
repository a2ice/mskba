import test from 'node:test';
import assert from 'node:assert/strict';
import {
    documentScrollProgress, initMobileAccountScrollProgress,
} from '../../resources/themes/mskba_app/js/mobile-account-scroll-flip.js';

test('progress tracks the full scrollable distance in both directions', () => {
    const doc = { scrollingElement: { scrollHeight: 1400, clientHeight: 400 } };
    for (const [scrollY, expected] of [[0, 0], [250, .25], [500, .5], [1000, 1], [250, .25]]) {
        assert.equal(documentScrollProgress(doc, { scrollY }), expected);
    }
});

test('elastic overscroll is clamped and a page without scroll stays empty', () => {
    const root = { scrollHeight: 1400, clientHeight: 400 };
    const doc = { scrollingElement: root };
    assert.equal(documentScrollProgress(doc, { scrollY: -30 }), 0);
    assert.equal(documentScrollProgress(doc, { scrollY: 1050 }), 1);
    root.scrollHeight = 400;
    assert.equal(documentScrollProgress(doc, { scrollY: 30 }), 0);
    root.clientHeight = 0;
    assert.equal(documentScrollProgress(doc, { scrollY: 30 }), 0);
});

test('browser binding initializes restored scroll and batches updates, including dynamic height changes', () => {
    const root = { scrollHeight: 1400, clientHeight: 400 };
    const listeners = {};
    let raf, count = 0, angle, resize, mediaChange;
    const coin = { style: { setProperty: (_, value) => { angle = parseFloat(value); } } };
    const media = { matches: true, addEventListener: (_, fn) => { mediaChange = fn; } };
    const doc = {
        scrollingElement: root, body: {},
        querySelector: () => coin, addEventListener: () => {},
    };
    const host = {
        scrollY: 250,
        matchMedia: () => media,
        addEventListener: (name, fn) => { listeners[name] = fn; },
        requestAnimationFrame: fn => { raf = fn; return ++count; },
        ResizeObserver: class {
            constructor(fn) { resize = fn; }
            observe() {}
        },
    };
    initMobileAccountScrollProgress(doc, host);
    assert.equal(angle, 90);
    host.scrollY = 500;
    listeners.scroll();
    listeners.scroll();
    assert.equal(count, 1);
    raf();
    assert.equal(angle, 180);
    root.scrollHeight = 2400;
    resize();
    raf();
    assert.equal(angle, 90);
    host.scrollY = 2000;
    listeners.pageshow();
    raf();
    assert.equal(angle, 360);
    media.matches = false;
    listeners.scroll();
    assert.equal(count, 3);
    media.matches = true;
    host.scrollY = -30;
    mediaChange();
    raf();
    assert.equal(angle, 0);
});
