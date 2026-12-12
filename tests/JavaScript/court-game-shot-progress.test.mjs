import test from 'node:test';
import assert from 'node:assert/strict';
import {applyShotProgress} from '../../resources/themes/mskba_app/js/court-game-shot-progress.js';
import {attemptProfile} from '../../resources/themes/mskba_app/js/court-game-rules.js';

test('shot progress follows the exact fixed steps and keeps each skill independent',()=>{
    const initial={three:5,mid:5,freeThrow:5,speed:null};
    const made={kind:'three',made:true,cap:950};
    const miss={...made,made:false};
    const next=applyShotProgress(initial,[made]);
    assert.deepEqual(next,{...initial,three:5.1});
    assert.deepEqual(applyShotProgress(next,Array(10).fill(miss)),initial);
    assert.deepEqual(applyShotProgress(initial,[{...made,cap:700},{...miss,cap:700}]),{...initial,three:5.129});
    assert.equal(applyShotProgress({three:9.99},[made]).three,10);
    assert.equal(applyShotProgress({three:.001},[miss]).three,0);
});

test('an off-target throw is classified by its direction, not the closest basket',()=>{
    const rings=[{center:{x:-12.425,y:3.05,z:0},scoring:{inside:1,freeThrowX:-8.2,keyHalfWidth:2.45,threePointRadius:6.6,zoneBoundary:3}},
        {center:{x:12.425,y:3.05,z:0},scoring:{inside:-1,freeThrowX:8.2,keyHalfWidth:2.45,threePointRadius:6.6,zoneBoundary:3}}];
    const shot=attemptProfile({x:4,y:1,z:0},{x:-3,y:1,z:0},rings,28);
    assert.equal(shot.key,'three');assert.equal(shot.maximum,.70);
    assert.equal(attemptProfile({x:-8.2,y:1,z:0},{x:-3,y:1,z:0},rings,28).key,'freeThrow');
});
