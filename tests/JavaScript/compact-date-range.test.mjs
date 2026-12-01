import test from 'node:test';
import assert from 'node:assert/strict';
import { compactDateLabel, normalizeDateRange } from '../../resources/js/components/compact-date-range.js';

test('compact period displays Russian dates without timezone shifts', () => {
    assert.equal(compactDateLabel('2026-12-01'), '1 дек 2026');
    assert.equal(compactDateLabel('2026-12-31'), '31 дек 2026');
    assert.equal(compactDateLabel('2027-01-01'), '1 янв 2027');
    assert.equal(compactDateLabel('', 'По'), 'По');
});
test('date range corrects only the opposite boundary when dates cross', () => {
    assert.deepEqual(normalizeDateRange('2027-01-01','2026-12-31','from'), ['2027-01-01','2027-01-01']);
    assert.deepEqual(normalizeDateRange('2026-12-01','2026-11-30','to'), ['2026-11-30','2026-11-30']);
    assert.deepEqual(normalizeDateRange('2026-11-01','2026-12-01','from'), ['2026-11-01','2026-12-01']);
});
