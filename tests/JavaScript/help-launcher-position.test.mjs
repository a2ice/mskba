import test from 'node:test';
import assert from 'node:assert/strict';
import { clampHelpPosition } from '../../resources/themes/mskba_app/js/help-launcher-position.js';

test('FAQ launcher can cross each edge by 45% of its compact size', () => {
    assert.deepEqual(clampHelpPosition(-100, -100, 50, 390, 844), { left: -22.5, top: -22.5 });
    assert.deepEqual(clampHelpPosition(900, 900, 50, 390, 844), { left: 362.5, top: 816.5 });
    assert.deepEqual(clampHelpPosition(100, 200, 46, 360, 640), { left: 100, top: 200 });
});
