import test from 'node:test';
import assert from 'node:assert/strict';
import {
    createAccountRotation, documentScrollPosition, nextProfileAngle, SCROLL_IDLE_MS,
} from '../../resources/themes/mskba_app/js/mobile-account-scroll-flip.js';

test('settling selects the profile face in the last scroll direction', () => {
    assert.equal(nextProfileAngle(200, 1), 540);
    assert.equal(nextProfileAngle(200, -1), 180);
    assert.equal(nextProfileAngle(-200, 1), -180);
    assert.equal(nextProfileAngle(-200, -1), -540);
    assert.equal(nextProfileAngle(180, 1), 180);
    assert.equal(nextProfileAngle(-180, -1), -180);
});

test('scroll series spins continuously, reverses in place, settles only after a full second', () => {
    const rotation = createAccountRotation(180);
    rotation.scroll(1, 0);
    for (let t = 20; t <= 480; t += 20) rotation.step(t);
    rotation.scroll(1, 500);
    const before = rotation.step(500).angle;
    assert.ok(before > 180);
    rotation.scroll(-1, 500);
    assert.equal(rotation.step(500).angle, before);
    assert.ok(rotation.step(520).angle < before);
    for (let t = 540; t <= 1480; t += 20) rotation.step(t);
    assert.equal(rotation.step(1499).mode, 'spin');
    const start = rotation.step(500 + SCROLL_IDLE_MS);
    assert.equal(start.mode, 'settle');
    assert.ok(rotation.step(1600).angle < start.angle);
    assert.deepEqual(rotation.step(2400), { angle: 180, running: false, mode: 'idle' });
});

test('new scroll during settling starts from the current angle', () => {
    const rotation = createAccountRotation(40);
    rotation.scroll(1, 0);
    for (let t = 20; t <= 1000; t += 20) rotation.step(t);
    const midway = rotation.step(1100).angle;
    rotation.scroll(-1, 1100);
    assert.equal(rotation.step(1100).angle, midway);
    assert.ok(rotation.step(1120).angle < midway);
});

test('elastic overscroll does not change the clamped document offset', () => {
    const doc = { scrollingElement: { scrollHeight: 1400, clientHeight: 400 } };
    assert.equal(documentScrollPosition(doc, { scrollY: -30 }), 0);
    assert.equal(documentScrollPosition(doc, { scrollY: 1050 }), 1000);
    assert.equal(documentScrollPosition(doc, { scrollY: 42 }), 42);
    assert.equal(documentScrollPosition({ scrollingElement: { scrollHeight: 300, clientHeight: 400 } }, { scrollY: 30 }), 0);
});
