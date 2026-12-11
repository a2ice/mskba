import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = path => readFileSync(new URL(path, import.meta.url), 'utf8');

test('venue slot payload marks ended public events using absolute end timestamp', () => {
    const handler = source('../../app/Modules/Venue/Application/UseCases/ShowVenueHandler.php');
    assert.match(handler, /isPastEvent = \$isPublicEvent && \$event->ends_at->lessThanOrEqualTo\(CarbonImmutable::now\('UTC'\)\)/);
    assert.match(handler, /'isPastEvent' => \$isPastEvent/);
    assert.match(handler, /'canJoin' => \$canJoin/);
});

