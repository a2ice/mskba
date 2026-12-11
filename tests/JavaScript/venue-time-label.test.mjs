import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { displayClock } from '../../resources/themes/mskba_app/js/venue-time-label.js';

test('end-of-day UI always uses 00:00 but preserves other clock labels', () => {
    assert.equal(displayClock('24:00'), '00:00');
    assert.equal(displayClock('23:59'), '00:00');
    assert.equal(displayClock('00:00'), '00:00');
    assert.equal(displayClock('23:30'), '23:30');
    assert.equal(displayClock('07:00'), '07:00');
});

test('all displayed calendar and slot clock labels go through displayClock', () => {
    const source = readFileSync(
        new URL('../../resources/themes/mskba_app/js/venue-detail.js', import.meta.url), 'utf8',
    );
    assert.match(source, /times\.textContent = displayClock\(slot\.starts_at\) \+ '–' \+ displayClock\(group\.last\.ends_at\)/);
    assert.match(source, /summary\.textContent = \[displayClock\(start\.starts_at\), '–', displayClock\(end\.ends_at\)/);
    assert.match(source, /displayClock\(response\.slots\[selection\.at\(-1\)\]\.ends_at\)/);
    assert.match(source, /hours\.textContent = displayClock\(data\.slots\[0\]\.starts_at\)/);
    // API, preview and submission must continue receiving original time.
    assert.match(source, /response\.date \+ 'T' \+ response\.slots\[selection\[0\]\]\.starts_at/);
});


