import {test} from 'node:test';
import assert from 'node:assert/strict';
import {photoProfile,createPhotoGate,flipPhotoRows,encodePhotoCanvas,createPhotoAlbum} from '../../resources/themes/mskba_app/js/court-photo.js';

test('photo budgets preserve agreed resolution and global shutter spacing',()=>{
 assert.deepEqual(photoProfile('eco'),{width:360,height:480,interval:30000});
 assert.deepEqual(photoProfile('auto'),{width:540,height:720,interval:15000});
 assert.deepEqual(photoProfile('high'),{width:720,height:960,interval:8000});
 assert.deepEqual(photoProfile('max'),photoProfile('high'));
});
test('shutter submits immediately and only one capture may be pending',async()=>{
 let t=0,release,submits=0;
 const gate=createPhotoGate(()=>t);
 const first=gate.run(15000,()=>{submits++;return new Promise(r=>release=r);});
 assert.equal(submits,1);assert.equal(gate.busy,true);
 t=20000;assert.equal(gate.run(15000,()=>assert.fail('second capture')),null);
 release('jpeg');assert.equal(await first,'jpeg');assert.equal(gate.busy,false);
 assert.equal(await gate.run(15000,()=>{submits++;return 'jpeg2';}),'jpeg2');
 t=34999;assert.equal(gate.canStart(15000),false);
 t=35000;assert.equal(gate.canStart(15000),true);
 assert.equal(submits,2);
});
test('failure releases busy flag and disposal discards unfinished photo',async()=>{
 let now=0;const g=createPhotoGate(()=>now);
 assert.equal(await g.run(1,()=>{throw Error('GPU failed');}),null);
 assert.equal(g.busy,false);now=2;
 let done;const p=g.run(1,()=>new Promise(r=>done=r));
 g.dispose();done('late jpeg');assert.equal(await p,null);assert.equal(g.canStart(0),false);
});
test('GPU bottom-up rows become correct top-down JPEG input',()=>{
 const source=Uint8Array.from([1,2,3,255,4,5,6,255,7,8,9,255,10,11,12,255]);
 const out=new Uint8ClampedArray(source.length);flipPhotoRows(source,out,2,2);
 assert.deepEqual([...out],[7,8,9,255,10,11,12,255,1,2,3,255,4,5,6,255]);
});
test('JPEG encoding uses asynchronous callback and never data URL',async()=>{
 let callback;
 const canvas={toDataURL:()=>assert.fail('blocking encoder'),toBlob(cb,type,q){assert.equal(type,'image/jpeg');assert.equal(q,.84);callback=cb;}};
 let resolved=false;const p=encodePhotoCanvas(canvas).then(b=>{resolved=true;return b;});
 assert.equal(resolved,false);callback('jpeg');assert.equal(await p,'jpeg');
 await assert.rejects(encodePhotoCanvas({}),/Asynchronous JPEG unavailable/);
 await assert.rejects(encodePhotoCanvas({toBlob:cb=>cb(null)}),/JPEG encoding failed/);
});
test('album keeps shutter time, author and caption, releases evicted blobs',()=>{
 let serial=0;const revoked=[];
 const album=createPhotoAlbum(10,{createObjectURL:()=> 'blob:'+ ++serial,revokeObjectURL:url=>revoked.push(url)});
 const job={bot:4,author:'Игрок',caption:'Бросок',kind:'play'};
 for(let i=0;i<11;i++)assert.equal(album.add(job,{jpeg:true},i),true);
 assert.equal(album.photos.length,10);assert.equal(album.photos[0].time,10);
 assert.equal(album.photos[0].author,'Игрок');assert.equal(album.photos[0].caption,'Бросок');
 assert.deepEqual(revoked,['blob:1']);album.dispose();assert.equal(revoked.length,11);
 assert.equal(album.add(job,{},12),false);assert.equal(album.photos.length,0);
});
