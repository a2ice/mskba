import test from 'node:test';
import assert from 'node:assert/strict';
import { normalizeFavoriteCount, canApplyFavoriteSync } from
    '../../resources/themes/mskba_app/js/favorite-counts-core.js';

test('favorite counter accepts only nonnegative safe integers', () => {
    assert.equal(normalizeFavoriteCount(null), null);
    assert.equal(normalizeFavoriteCount(''), null);
    assert.equal(normalizeFavoriteCount(-1), null);
    assert.equal(normalizeFavoriteCount('1.5'), null);
    assert.equal(normalizeFavoriteCount('not-a-number'), null);
    assert.equal(normalizeFavoriteCount(0), 0);
    assert.equal(normalizeFavoriteCount('19'), 19);
    assert.equal(normalizeFavoriteCount(Number.MAX_SAFE_INTEGER + 1), null);
});

test('stale count-sync responses cannot overwrite a newer action or websocket event', () => {
    assert.equal(canApplyFavoriteSync(2, 3, 7, 7), false);
    assert.equal(canApplyFavoriteSync(2, 2, 7, 8), false);
    assert.equal(canApplyFavoriteSync(2, 2, 8, 8), true);
});

