import test from 'node:test';
import assert from 'node:assert/strict';
import { makeVenueDraft, validVenueDraft, draftCourtIndices, remapVenueFields } from '../../resources/themes/mskba_app/js/venue-creator-draft.js';

test('multipart draft retains photo and repeated fields but never the old CSRF token', () => {
    const photo={size:4096,name:'court.png'};
    const fields=[
        ['_token','old-secret'], ['name','Корт'], ['photo',photo],
        ['initial_courts[0][name]','Первый'], ['initial_courts[4][name]','Второй'],
        ['initial_courts[4][amenity_ids][]','7'], ['initial_courts[4][amenity_ids][]','8'],
        ['location[address_selected]','1'], ['location[metro_station_ids][]','10'],
    ];
    const draft=makeVenueDraft(fields,'/venues/create?from=catalog',100);
    assert.equal(draft.photo,photo);
    assert.ok(!draft.fields.some(([name])=>name==='_token'));
    assert.deepEqual(draftCourtIndices(draft.fields),['0','4']);
    const restored=remapVenueFields(draft.fields,['0','1']);
    assert.deepEqual(restored.get('initial_courts[1][name]'),['Второй']);
    assert.deepEqual(restored.get('initial_courts[1][amenity_ids][]'),['7','8']);
    assert.deepEqual(restored.get('location[address_selected]'),['1']);
    assert.deepEqual(restored.get('location[metro_station_ids][]'),['10']);
    assert.ok(!restored.has('initial_courts[4][name]'));
});

test('draft is bound to the exact return URL and expires after 30 minutes', () => {
    const draft=makeVenueDraft([['name','Корт']],'/venues/create?from=catalog',100);
    assert.ok(validVenueDraft(draft,draft.path,100));
    assert.ok(validVenueDraft(draft,draft.path,100+30*60*1000));
    assert.ok(!validVenueDraft(draft,draft.path,101+30*60*1000));
    assert.ok(!validVenueDraft(draft,'/venues/create',100));
    assert.ok(!validVenueDraft(draft,draft.path,99));
    assert.throws(()=>makeVenueDraft([['photo',{size:10*1024*1024+1}]],draft.path));
});


test('r5.3 keeps banner files separate from fields and preserves sparse court identity', () => {
    const image={size:4096,name:'banner.webp'};
    const draft=makeVenueDraft([
        ['initial_courts[0][name]','First'],
        ['initial_courts[4][name]','Second'],
        ['initial_courts[4][visual_settings][banner][mode]','image'],
        ['initial_courts[4][banner_image]',image],
    ],'/venues/create');
    assert.deepEqual(draft.bannerFiles,[['initial_courts[4][banner_image]',image]]);
    assert.deepEqual(draftCourtIndices(draft.fields),['0','4']);
    assert.equal(draft.fields.some(([name])=>name.endsWith('[banner_image]')),false);
    assert.throws(()=>makeVenueDraft([['initial_courts[0][banner_image]',{size:5*1024*1024+1}]],draft.path));
});


test('r5.6 center logo survives the existing guest draft file contract', () => {
    const logo={size:4096,name:'logo.png'};
    const draft=makeVenueDraft([
        ['initial_courts[7][name]','Hall'],
        ['initial_courts[7][visual_settings][center_logo][enabled]','1'],
        ['initial_courts[7][center_logo_image]',logo],
    ],'/venues/create');
    assert.deepEqual(draft.bannerFiles,[['initial_courts[7][center_logo_image]',logo]]);
    assert.deepEqual(draftCourtIndices(draft.fields),['7']);
});
