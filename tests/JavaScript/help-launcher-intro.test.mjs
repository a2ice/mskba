import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    HELP_LAUNCHER_DELAY_MS,
    initHelpLauncherIntro,
} from '../../resources/themes/mskba_app/js/help-launcher-intro.js';

function fixture({ reducedMotion = false, readyState = 'loading', size = '50px', labelWidth = 80, venue = false } = {}) {
    const classes = new Set();
    const buttonListeners = {};
    const windowListeners = {};
    const timers = [];
    const properties = {};
    const label = { getBoundingClientRect: () => ({ width: labelWidth }) };
    const button = {
        classList: {
            add: (...names) => names.forEach((name) => classes.add(name)),
            remove: (...names) => names.forEach((name) => classes.delete(name)),
        },
        querySelector: (selector) => selector === '[data-help-intro-label]' ? label : null,
        hasAttribute: () => false,
        addEventListener: (name, handler) => { buttonListeners[name] = handler; },
        style: { setProperty: (name, value) => { properties[name] = value; } },
    };
    const doc = {
        readyState,
        querySelector: (selector) => selector === (venue ? '[data-venue-floating-create]' : '[data-help-launcher]') ? button : null,
    };
    const host = {
        matchMedia: () => ({ matches: reducedMotion }),
        getComputedStyle: () => ({ getPropertyValue: () => size }),
        addEventListener: (name, handler) => { windowListeners[name] = handler; },
        setTimeout: (callback, delay) => {
            const timer = { callback, delay, cancelled: false };
            timers.push(timer);
            return timer;
        },
        clearTimeout: (timer) => { timer.cancelled = true; },
    };
    initHelpLauncherIntro(doc, host);
    return { classes, windowListeners, buttonListeners, timers, properties };
}



test('reduced-motion mode shows the unchanged circular button immediately', () => {
    const f = fixture({ reducedMotion: true });
    assert.equal(f.classes.size, 0);
    assert.equal(f.timers.length, 0);
    assert.equal(f.windowListeners.load, undefined);
});

test('keyboard focus cancels a pending animation and keeps the button visible', () => {
    const f = fixture({ readyState: 'complete' });
    f.buttonListeners.focus();
    assert.equal(f.classes.has('is-pending-intro'), false);
    assert.equal(f.timers[0].cancelled, true);
    f.timers[0].callback();
    assert.equal(f.classes.has('is-introducing'), false);
});


