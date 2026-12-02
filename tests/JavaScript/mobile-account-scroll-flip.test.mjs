import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    createAccountRotation, documentScrollPosition, nextProfileAngle, SCROLL_IDLE_MS,
    ROTATION_DEG_PER_PX, initMobileAccountScrollFlip,
} from '../../resources/themes/mskba_app/js/mobile-account-scroll-flip.js';

test('settling selects the nearest profile face, not the next full turn in scroll direction', () => {
    assert.equal(nextProfileAngle(200), 180);
    assert.equal(nextProfileAngle(400), 540);
    assert.equal(nextProfileAngle(-200), -180);
    assert.equal(nextProfileAngle(180), 180);
    assert.equal(nextProfileAngle(-180), -180);
});

test('same scroll distance yields same rotation regardless of time or event count', () => {
    const a = createAccountRotation(180);
    const b = createAccountRotation(180);
    a.scroll(2000, 0);
    for (let i = 0; i < 10; i++) b.scroll(200, i * 80);
    assert.equal(a.step(900).angle, 540);
    assert.equal(b.step(900).angle, 540);
    assert.equal(a.step(900).running, false);
});

test('short, medium and strong scrolls move proportionally; reversing undoes the same displacement', () => {
    const rotation = createAccountRotation(180);
    assert.equal(rotation.scroll(200, 0), 216);
    assert.equal(rotation.scroll(300, 100), 270);
    assert.equal(rotation.scroll(500, 200), 360);
    assert.equal(rotation.scroll(-1000, 300), 180);
    assert.equal(ROTATION_DEG_PER_PX, .18);
});

test('angle freezes during the entire pause; settling starts after 1000ms', () => {
    const rotation = createAccountRotation(180);
    const angle = rotation.scroll(200, 100);
    assert.deepEqual(rotation.step(1099), { angle, running: false, mode: 'waiting' });
    assert.deepEqual(rotation.step(100 + SCROLL_IDLE_MS), { angle, running: true, mode: 'settle' });
    assert.ok(rotation.step(1200).angle < angle);
    assert.deepEqual(rotation.step(1600), { angle: 180, running: false, mode: 'idle' });
});

test('new scroll during settling starts from last rendered angle', () => {
    const rotation = createAccountRotation(180);
    rotation.scroll(500, 0);
    rotation.step(1000);
    const midway = rotation.step(1100).angle;
    assert.equal(rotation.scroll(-50, 1100), midway - 9);
    assert.deepEqual(rotation.step(2099), { angle: midway - 9, running: false, mode: 'waiting' });
});

test('elastic overscroll does not change the clamped document offset', () => {
    const doc = { scrollingElement: { scrollHeight: 1400, clientHeight: 400 } };
    assert.equal(documentScrollPosition(doc, { scrollY: -30 }), 0);
    assert.equal(documentScrollPosition(doc, { scrollY: 1050 }), 1000);
    assert.equal(documentScrollPosition(doc, { scrollY: 42 }), 42);
    assert.equal(documentScrollPosition({ scrollingElement: { scrollHeight: 300, clientHeight: 400 } }, { scrollY: 30 }), 0);
});

test('browser binding updates by real displacement and schedules no animation frame while waiting', () => {
    const listeners = {};
    let now = 0, angle, timer, rafCount = 0;
    const attributes = new Set();
    const face = {
        style: { setProperty: (_, value) => { angle = parseFloat(value); } },
        setAttribute: name => attributes.add(name),
        hasAttribute: name => attributes.has(name),
    };
    const doc = {
        scrollingElement: { scrollHeight: 3000, clientHeight: 600 },
        body: { classList: { contains: () => false } },
        querySelector: selector => selector === '.app-mobile-primary__account-flip' ? face : null,
        addEventListener: () => {},
    };
    const host = {
        scrollY: 0,
        matchMedia: () => ({ matches: true }),
        getComputedStyle: () => ({ transform: 'matrix3d(-1,0,0,0,0,1,0,0,0,0,-1,0,0,0,0,1)' }),
        performance: { now: () => now },
        addEventListener: (name, fn) => { listeners[name] = fn; },
        setTimeout: fn => { timer = fn; return 1; },
        clearTimeout: () => { timer = null; },
        requestAnimationFrame: () => { rafCount++; return 2; },
        cancelAnimationFrame: () => {},
    };
    initMobileAccountScrollFlip(doc, host);
    host.scrollY = 200;
    listeners.scroll();
    assert.equal(angle, -144);
    assert.equal(rafCount, 0);
    now = 200;
    host.scrollY = 100;
    listeners.scroll();
    assert.equal(angle, -162);
    assert.equal(rafCount, 0);
    now = 1200;
    timer();
    assert.equal(rafCount, 1);
});

test('stationary container owns the single border; rotating faces have none', () => {
    const css = readFileSync(new URL('../../resources/themes/mskba_app/css/mobile-primary-bar.css', import.meta.url), 'utf8');
    const blade = readFileSync(new URL('../../resources/themes/mskba_app/views/partials/mobile-account-button.blade.php', import.meta.url), 'utf8');
    assert.match(blade, /class="app-mobile-primary__account-coin"[^>]*>\s*<span class="app-mobile-primary__account-flip"/);
    assert.match(css, /\.app-mobile-primary__account-coin::after\s*\{[^}]*border: 2px solid #e87524/);
    assert.match(css, /\.app-mobile-primary__home-mark\s*\{[^}]*border: 0/);
    assert.match(css, /\.app-mobile-primary__account-face\s*\{[^}]*border: 0/);
});

test('account coin perspective belongs to the stationary parent, not the rotating face', () => {
    const css = readFileSync(new URL('../../resources/themes/mskba_app/css/mobile-primary-bar.css', import.meta.url), 'utf8');
    const parent = css.match(/\.app-mobile-primary__account-coin\s*\{([^}]+)\}/)?.[1];
    const face = css.match(/\.app-mobile-primary__account-flip\s*\{([^}]+)\}/)?.[1];
    assert.ok(parent && face);
    assert.match(parent, /(?:^|;\s*)perspective: 140px;/);
    assert.match(parent, /perspective-origin: center;/);
    assert.doesNotMatch(parent, /(?:^|;\s*)transform:/);
    assert.match(face, /transform-style: preserve-3d;/);
    assert.doesNotMatch(face, /(?:^|;\s*)perspective:/);
});
