import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');


test('lightbox requires image anchor, safe URL, and supports accessible controls', () => {
    const script = source('resources/themes/mskba_app/js/venue-description-lightbox.js');
    assert.match(script, /data-venue-lightbox/);
    assert.match(script, /anchor\.querySelector\('img'\)/);
    assert.match(script, /\['http:', 'https:'\]/);
    assert.match(script, /'ArrowLeft'/);
    assert.match(script, /'ArrowRight'/);
    assert.match(script, /\.showModal\(\)/);
    assert.match(script, /downOnBackdrop/);
    assert.match(script, /data-venue-occupancy-day/);
});


test('backoffice editor embeds safe gallery and venue action markup', () => {
    const editor = source('app/Filament/Backoffice/Resources/Venues/VenueResource.php');
    assert.match(editor, /insertVenueDescriptionPhotos/);
    assert.match(editor, /insertVenueDescriptionAction/);
    assert.match(editor, /data-venue-lightbox="venue-photos"/);
    assert.match(editor, /data-venue-rental-open="1"/);
    assert.match(editor, /data-venue-play-open="1"/);
});
